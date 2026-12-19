<?php

namespace App\Services;

use App\Enums\AlertEventType;
use App\Enums\AlertSeverity;
use App\Enums\AssetType;
use App\Enums\CaseStatus;
use App\Enums\IncidentStatus;
use App\Enums\RuleCode;
use App\Models\Alert;
use App\Models\Client;
use App\Models\CorrelationRule;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Support\CorrelationOutcome;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns stored alerts into incidents (FR-3, FR-4, FR-5; Section 3.5.3.1, Figure 3.26).
 *
 * Order for each alert: whitelist (decided at ingestion) → rules by precedence → automatic case
 * for a Critical alert or malware on a server → otherwise the alert stays New for triage.
 *
 * Every rule only looks at alerts of the same client (platform alerts, which have no client,
 * form their own group), within the rule's window measured on detected_at, so an alert that
 * arrives late still lands with the events it belongs to.
 */
class CorrelationEngine
{
    /**
     * Decision D-1: the most specific rule first. With R1 first, a brute force from one IP would be
     * grouped by R1 after two alerts and R2's escalation to High (FR-5) would never happen.
     * Automatic cases come before all of these in effect: a Critical alert or server malware joins the
     * open incident a rule matches, and otherwise gets an incident of its own at once (see process()).
     */
    private const PRECEDENCE = [RuleCode::R2, RuleCode::R1, RuleCode::R3, RuleCode::R4];

    /** The most related alerts one rule looks at for one incoming alert (the nearest in time). */
    public const RELATED_CAP = 500;

    public function __construct(private IncidentService $incidents) {}

    public function process(Alert $alert): CorrelationOutcome
    {
        // Retried up to three times on a deadlock, so a victim is correlated rather than left New (review findings F2, 7).
        return DB::transaction(function () use ($alert) {
            // First statement, before any read: two alerts of one client never build two incidents at once.
            $this->lockGroup($alert);

            $alert = Alert::whereKey($alert->id)->lockForUpdate()->firstOrFail();

            if ($alert->whitelist_entry_id !== null) {
                return new CorrelationOutcome('suppressed');
            }
            // A batch is stored first and correlated after, so a broad rule may already have grouped this
            // alert while an earlier one was processed. More specific rules still get their look at it:
            // otherwise R1 could hide a brute force and its escalation to High (FR-5, decision D-1).
            $linkedBy = $this->linkedBy($alert);
            if ($alert->status !== 'new' && $linkedBy === null) {
                return new CorrelationOutcome('skipped', $alert->correlation_rule, $alert->incident_id);
            }

            $rules = CorrelationRule::where('enabled', true)->get()->keyBy(fn (CorrelationRule $r) => $r->code->value);

            foreach (self::PRECEDENCE as $code) {
                if ($linkedBy !== null && ! $this->precedes($code, $linkedBy)) {
                    return new CorrelationOutcome('skipped', $linkedBy, $alert->incident_id);
                }

                $rule = $rules->get($code->value);
                $match = $rule ? $this->matchRule($code, $alert, $rule) : null;
                if ($match !== null) {
                    return $this->group($alert, $code, $match['alerts'], $match['escalated'], $match['title'] ?? $this->title($code, $alert));
                }
            }

            if (self::needsCaseAtOnce($alert)) {
                // The same problem on the same asset joins the case that is still being worked (no time limit).
                if ($open = $this->openAutoIncident($alert)) {
                    $this->incidents->attach($open, collect([$alert]), RuleCode::Auto);

                    return new CorrelationOutcome('linked', RuleCode::Auto, $open->id);
                }
                $incident = $this->incidents->open(RuleCode::Auto, $this->title(RuleCode::Auto, $alert), $alert->client_id, collect([$alert]));

                return new CorrelationOutcome('linked', RuleCode::Auto, $incident->id, created: true);
            }

            return new CorrelationOutcome('new');
        }, attempts: 3);
    }

    /**
     * Client row for client alerts; the internal SOC Platform source row for platform alerts.
     * Protected only so the concurrency check (docs/sprints/sprint-3/concurrency-check.txt) could run a control without it.
     */
    protected function lockGroup(Alert $alert): void
    {
        $this->incidents->lockGroup($alert->client_id);
    }

    /**
     * An open Auto incident of this client group whose case is Open or In Progress and holds an alert with this
     * asset and event type. "Other" says nothing about the problem, so there the title must match too. A case
     * whose severity was set by hand below this alert's would hide it, so that one is left alone.
     */
    private function openAutoIncident(Alert $alert): ?Incident
    {
        return Incident::where('rule', RuleCode::Auto->value)
            ->where('status', IncidentStatus::Open->value)
            ->when($alert->client_id === null,
                fn (Builder $q) => $q->whereNull('client_id'),
                fn (Builder $q) => $q->where('client_id', $alert->client_id))
            ->whereHas('incidentCase', fn (Builder $q) => $q->whereIn('status', [CaseStatus::Open->value, CaseStatus::InProgress->value]))
            ->whereHas('alerts', fn (Builder $q) => $q->where('status', 'linked')
                ->where('asset', $alert->asset)->where('event_type', $alert->event_type->value)
                ->when($alert->event_type === AlertEventType::Other, fn (Builder $q) => $q->where('title', $alert->title)))
            ->with('incidentCase')->orderBy('id')->get()
            ->first(fn (Incident $i) => ! $i->incidentCase->severity_manual
                || $this->incidents->highest([$i->incidentCase->severity, $alert->severity]) === $i->incidentCase->severity);
    }

    /** The rule that linked this alert to an incident that is still open; null for any other alert. */
    private function linkedBy(Alert $alert): ?RuleCode
    {
        $open = $alert->status === 'linked'
            && Incident::whereKey($alert->incident_id)->where('status', IncidentStatus::Open->value)->exists();

        return $open && $alert->correlation_rule !== RuleCode::Auto ? $alert->correlation_rule : null;
    }

    /** @return array{alerts: Collection<int, Alert>, escalated: bool, title?: string}|null */
    private function matchRule(RuleCode $code, Alert $alert, CorrelationRule $rule): ?array
    {
        return match ($code) {
            RuleCode::R1 => $this->matchSameIp($alert, $rule),
            RuleCode::R2 => $this->matchBruteForce($alert, $rule),
            RuleCode::R3 => $this->matchSameAsset($alert, $rule),
            RuleCode::R4 => $this->matchSameEvent($alert, $rule),
            RuleCode::Auto => null,
        };
    }

    /** R1: threshold or more alerts from the same source IP within the window. */
    private function matchSameIp(Alert $alert, CorrelationRule $rule): ?array
    {
        if ($alert->source_ip === null) {
            return null;
        }

        $related = $this->nearest($this->related($alert, $rule->window_minutes)->where('source_ip', $alert->source_ip), $alert);

        return $this->spanOrContinuation(RuleCode::R1, $alert, $related, $rule, fn (Alert $a) => $a->id);
    }

    /**
     * R2: threshold or more failed logins on one account or one host within the window (wireframe 08).
     * The host check catches an attacker who tries many usernames. A successful login from an IP of that brute force joins
     * it and raises the incident to at least escalate_to (FR-5).
     */
    private function matchBruteForce(Alert $alert, CorrelationRule $rule): ?array
    {
        if ($alert->event_type === AlertEventType::AuthSuccess) {
            return $this->matchSuccessAfterBruteForce($alert, $rule);
        }
        if ($alert->event_type !== AlertEventType::AuthFailure) {
            return null;
        }

        foreach (array_filter(['username' => $alert->username, 'asset' => $alert->asset]) as $column => $target) {
            $related = $this->nearest($this->related($alert, $rule->window_minutes)
                ->where('event_type', AlertEventType::AuthFailure->value)->where($column, $target), $alert);
            $match = $this->spanOrContinuation(RuleCode::R2, $alert, $related, $rule, fn (Alert $a) => $a->id);

            if ($match !== null) {
                return $match + ['title' => "Brute force against {$target}"];
            }
        }

        return null;
    }

    /** Threshold or more failures from the same IP in the window before this successful login. */
    private function matchSuccessAfterBruteForce(Alert $alert, CorrelationRule $rule): ?array
    {
        if ($alert->source_ip === null) {
            return null;
        }

        $failures = $this->eligible($alert)
            ->where('event_type', AlertEventType::AuthFailure->value)
            ->where('source_ip', $alert->source_ip)
            ->whereBetween('detected_at', [$alert->detected_at->copy()->subMinutes($rule->window_minutes), $alert->detected_at])
            ->get();

        // The first failures may have left the window: those R2 already put in an open incident still count. Only this
        // IP's, so a user who mistypes once on a host under attack is not taken for the attacker.
        $inR2 = $failures->where('correlation_rule', RuleCode::R2)->pluck('incident_id')->unique();
        if ($failures->count() < $rule->threshold
            && Alert::whereIn('incident_id', $inR2)->where('status', 'linked')->where('event_type', AlertEventType::AuthFailure->value)
                ->where('source_ip', $alert->source_ip)->count() < $rule->threshold) {
            return null;
        }

        return ['alerts' => $failures->push($alert), 'escalated' => true];
    }

    /** R3: threshold or more different tools reporting on the same asset within the window. */
    private function matchSameAsset(Alert $alert, CorrelationRule $rule): ?array
    {
        $related = $this->nearest($this->related($alert, $rule->window_minutes)->where('asset', $alert->asset), $alert);

        return $this->spanOrContinuation(RuleCode::R3, $alert, $related, $rule, fn (Alert $a) => $a->source_tool);
    }

    /** R4: the same event type on threshold or more different assets within the window. */
    private function matchSameEvent(Alert $alert, CorrelationRule $rule): ?array
    {
        $related = $this->nearest($this->related($alert, $rule->window_minutes)->where('event_type', $alert->event_type->value), $alert);

        return $this->spanOrContinuation(RuleCode::R4, $alert, $related, $rule, fn (Alert $a) => $a->asset);
    }

    /**
     * A rule matches when some window-long span containing the alert reaches the threshold
     * (the alerts of that span are the group), or when a related alert already sits in an open
     * incident built by the same rule: an attack that is still going on keeps its incident.
     *
     * @param  Collection<int, Alert>  $related  sorted by detected_at, the alert itself included
     * @param  callable(Alert): (int|string|null)  $key  what the rule counts: distinct keys in the span
     */
    private function spanOrContinuation(RuleCode $code, Alert $alert, Collection $related, CorrelationRule $rule, callable $key): ?array
    {
        [$span, $score] = $this->busiestSpan($related, $alert->detected_at, $rule->window_minutes, $key);
        if ($span !== null && $score >= $rule->threshold) {
            return ['alerts' => $span, 'escalated' => false];
        }

        $openIds = $this->openIncidentIds($related);
        $continuing = $related->filter(fn (Alert $a) => $a->incident_id !== null && isset($openIds[$a->incident_id])
            && $openIds[$a->incident_id] === $code->value);

        return $continuing->isEmpty() ? null : ['alerts' => $continuing->push($alert), 'escalated' => false];
    }

    /**
     * The alerts of the window-long span [start, start + window] that contains $at and scores highest
     * (the number of distinct keys in it); the earliest such span wins a tie. Window edges are inclusive.
     *
     * One pass with two pointers over the time-sorted alerts (review finding F1: the earlier version
     * rebuilt every span from scratch, O(n²), and took seconds per alert while holding the client lock).
     *
     * @param  Collection<int, Alert>  $alerts  sorted by detected_at
     * @param  callable(Alert): (int|string|null)  $key
     * @return array{0: ?Collection<int, Alert>, 1: int}
     */
    private function busiestSpan(Collection $alerts, Carbon $at, int $minutes, callable $key): array
    {
        $list = $alerts->values()->all();
        $times = array_map(fn (Alert $a) => $a->detected_at->getTimestamp(), $list);
        $keys = array_map(fn (Alert $a) => mb_strtolower((string) $key($a)), $list);
        $count = count($list);
        $atTs = $at->getTimestamp();
        $width = $minutes * 60;

        $seen = [];     // key => occurrences inside [i, j)
        $distinct = 0;
        $j = 0;
        [$bestFrom, $bestTo, $bestScore] = [null, null, 0];

        for ($i = 0; $i < $count; $i++) {
            if ($i > 0) {
                // Drop the previous start from the span.
                $k = $keys[$i - 1];
                if (--$seen[$k] === 0) {
                    unset($seen[$k]);
                    $distinct--;
                }
            }
            if ($times[$i] > $atTs) {
                break;
            }
            $end = $times[$i] + $width;
            while ($j < $count && $times[$j] <= $end) {
                $k = $keys[$j++];
                if (! isset($seen[$k])) {
                    $seen[$k] = 0;
                    $distinct++;
                }
                $seen[$k]++;
            }
            // Several alerts at one time: only the first of them starts a span (the same span for all).
            if (($i > 0 && $times[$i - 1] === $times[$i]) || $end < $atTs) {
                continue;
            }
            if ($distinct > $bestScore) {
                [$bestFrom, $bestTo, $bestScore] = [$i, $j, $distinct];
            }
        }

        if ($bestFrom === null) {
            return [null, 0];
        }

        return [collect(array_slice($list, $bestFrom, $bestTo - $bestFrom)), $bestScore];
    }

    /**
     * At most RELATED_CAP related alerts, the ones detected closest to this alert, back in
     * detected_at order. Bounds the work (and the group) for one alert when a noisy source sends
     * thousands of alerts inside one window (review finding F1).
     *
     * @return Collection<int, Alert>
     */
    private function nearest(Builder $related, Alert $alert): Collection
    {
        return $related->reorder()
            ->orderByRaw('ABS(TIMESTAMPDIFF(SECOND, detected_at, ?))', [$alert->detected_at->format('Y-m-d H:i:s')])
            ->orderBy('id')
            ->limit(self::RELATED_CAP)
            ->get()
            ->sortBy([['detected_at', 'asc'], ['id', 'asc']])
            ->values();
    }

    /** Alerts a rule may group with this one: same client group, within the window either side. */
    private function related(Alert $alert, int $minutes): Builder
    {
        return $this->eligible($alert)->whereBetween('detected_at', [
            $alert->detected_at->copy()->subMinutes($minutes),
            $alert->detected_at->copy()->addMinutes($minutes),
        ]);
    }

    /**
     * Same client (or the platform group), and either still New or linked to an open incident.
     * Suppressed alerts, false positives and alerts of merged or dismissed incidents never count.
     */
    private function eligible(Alert $alert): Builder
    {
        return Alert::query()
            ->when($alert->client_id === null,
                fn (Builder $q) => $q->whereNull('client_id'),
                fn (Builder $q) => $q->where('client_id', $alert->client_id))
            ->where(fn (Builder $q) => $q->where('status', 'new')
                ->orWhere(fn (Builder $q) => $q->where('status', 'linked')
                    ->whereIn('incident_id', Incident::select('id')->where('status', IncidentStatus::Open->value))))
            ->orderBy('detected_at')->orderBy('id');
    }

    /**
     * Join the open incident one of the group already belongs to (no duplicate cases, FR-5),
     * or open one incident with its case for the whole group.
     *
     * @param  Collection<int, Alert>  $group
     */
    private function group(Alert $alert, RuleCode $code, Collection $group, bool $escalated, string $title): CorrelationOutcome
    {
        $openIds = $this->openIncidentIds($group);
        $newOnes = $group->filter(fn (Alert $a) => $a->status === 'new')->unique('id')->values();

        if ($openIds === []) {
            $incident = $this->incidents->open($code, $title, $alert->client_id, $newOnes);

            return new CorrelationOutcome('linked', $code, $incident->id, created: true, escalated: $escalated);
        }

        // Several open incidents in the group: prefer one built by this rule, then the oldest.
        // An alert that is already linked stays in its own incident: only an analyst moves alerts.
        $incidentId = $alert->incident_id ?? (array_search($code->value, $openIds, true) ?: array_key_first($openIds));
        $incident = Incident::findOrFail($incidentId);

        // A more specific rule takes over the incident (D-1), e.g. R1 grouped the first failures and R2 now sees the brute force.
        if ($incident->rule !== RuleCode::Auto && $this->precedes($code, $incident->rule)) {
            $incident->forceFill(['rule' => $code, 'title' => mb_substr($title, 0, 200)])->save();
            // The case carries the incident's title (Sprint 4); it follows this automatic retitle.
            IncidentCase::where('incident_id', $incident->id)->update(['title' => $incident->title]);
        }

        // The alert itself takes the more specific rule too (the escalation is read from it).
        $this->incidents->attach($incident, $alert->status === 'new' ? $newOnes : $newOnes->push($alert), $code);

        return new CorrelationOutcome('linked', $code, $incident->id, escalated: $escalated);
    }

    /**
     * @param  Collection<int, Alert>  $alerts
     * @return array<int, string> open incident id => its rule code, oldest first
     */
    private function openIncidentIds(Collection $alerts): array
    {
        $ids = $alerts->pluck('incident_id')->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return Incident::whereIn('id', $ids)->where('status', IncidentStatus::Open->value)->orderBy('id')
            ->get(['id', 'rule'])->mapWithKeys(fn (Incident $i) => [$i->id => $i->rule->value])->all();
    }

    private function precedes(RuleCode $a, RuleCode $b): bool
    {
        return array_search($a, self::PRECEDENCE, true) < array_search($b, self::PRECEDENCE, true);
    }

    /** FR-5: a Critical alert, or malware on a server, gets a case straight away. Also read by the processing trace. */
    public static function needsCaseAtOnce(Alert $alert): bool
    {
        return $alert->severity === AlertSeverity::Critical
            || ($alert->event_type === AlertEventType::Malware && $alert->asset_type === AssetType::Server);
    }

    private function title(RuleCode $code, Alert $alert): string
    {
        return match ($code) {
            RuleCode::R1 => "Several alerts from {$alert->source_ip}",
            RuleCode::R2 => 'Brute force against '.($alert->username ?? $alert->asset),
            RuleCode::R3 => "Several tools alerting on {$alert->asset}",
            RuleCode::R4 => "{$alert->event_type->label()} on several hosts",
            RuleCode::Auto => $alert->severity === AlertSeverity::Critical
                ? "Critical: {$alert->title}"
                : "Malware on server {$alert->asset}",
        };
    }
}
