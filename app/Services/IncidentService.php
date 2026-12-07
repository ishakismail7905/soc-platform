<?php

namespace App\Services;

use App\Enums\AlertEventType;
use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\IncidentStatus;
use App\Enums\RuleCode;
use App\Models\Alert;
use App\Models\AlertSource;
use App\Models\Client;
use App\Models\CorrelationRule;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Models\User;
use App\Support\AuditEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Incidents and their cases (FR-5, decision D-2: one case per incident, created together).
 * open/attach/recalculate/dismiss: callers hold the client lock (CorrelationEngine::process, TriageService).
 * split/move/merge (wireframe 07) take it themselves, then lock the incidents and alerts involved.
 */
class IncidentService
{
    private ?int $internalSourceId = null;

    public function __construct(private ActivityLogger $logger, private TargetCalculator $targets) {}

    /**
     * Serialise every change to one client's incidents: correlation and analyst triage take this
     * lock first, inside their transaction. Platform alerts (client null) lock the internal source row.
     */
    public function lockGroup(?int $clientId): void
    {
        if ($clientId !== null) {
            Client::whereKey($clientId)->lockForUpdate()->first();
        } else {
            // Found without a lock, then locked by primary key: a locking read on is_internal would
            // lock every row it scans on the way (review finding F4).
            $this->internalSourceId ??= AlertSource::where('is_internal', true)->value('id')
                ?? throw new RuntimeException('The internal SOC Platform alert source is missing; run the migrations.');
            AlertSource::whereKey($this->internalSourceId)->lockForUpdate()->first();
        }
    }

    /**
     * Write an audit row once the transaction holding the client lock has committed (or at once
     * outside a transaction; dropped if it rolls back). Review finding F2: ActivityLogger locks the
     * newest log row and then inserts a row whose client_id foreign key needs a shared lock on the
     * client row. Logging while holding the client lock took those two locks in the opposite order
     * to every other audit write for that client, and MySQL killed one side with a deadlock (1213).
     * Now the client lock is always released before the log lock is taken.
     */
    public function logAfterCommit(string $event, ?Model $subject, array $properties, ?User $actor = null): void
    {
        DB::afterCommit(fn () => $this->logger->log($event, $subject, $properties, $actor));
    }

    /**
     * Open an incident with its case for these alerts of one client (or of the platform, client null).
     *
     * @param  Collection<int, Alert>  $alerts
     */
    public function open(RuleCode $rule, string $title, ?int $clientId, Collection $alerts): Incident
    {
        [$incident, $case] = $this->create($rule, $title, $clientId, $alerts);

        // Logged first, so an escalation on the same alerts follows it in the case history.
        // Opened by the system, not by a person; if an upload triggered it, the uploader is the actor on the row.
        $this->logAfterCommit(AuditEvent::INCIDENT_CREATED, $incident, [
            'client_id' => $clientId,
            'automatic' => true,
            'rule' => $rule->value,
            'severity' => $incident->severity->value,
            'case' => $case->reference(),
            'alerts' => $alerts->pluck('id')->sort()->values()->all(),
        ]);

        $this->attach($incident, $alerts, $rule);

        return $incident;
    }

    /**
     * Wireframe 07 "Split selected into new incident": the selected alerts leave this incident for a
     * new one (same rule) with its own case. Splitting out every alert is refused: it would only rename it.
     *
     * @param  list<int>  $alertIds
     */
    public function split(Incident $source, array $alertIds, string $reason, User $actor): Incident
    {
        return DB::transaction(function () use ($source, $alertIds, $reason, $actor) {
            $this->lockGroup($source->client_id);
            $source = $this->lockOpen($source, 'incident');
            $this->cases()->guardTriage($this->lockCase($source), $actor, 'incident');
            $alerts = $this->lockSelected($source, $alertIds);
            if ($alerts->count() === $source->alerts()->where('status', 'linked')->count()) {
                throw ValidationException::withMessages(['alerts' => 'Select fewer than all the alerts: splitting every alert out would leave this incident empty. Nothing was changed.']);
            }
            $before = $source->severity;

            $title = Str::limit($source->title, 170).' (split from '.$source->reference().')';
            [$new, $case] = $this->create($source->rule, $title, $source->client_id, $alerts);
            $this->relink($alerts, $new);
            $this->recalculate($new); // born in this split: its severity is part of INCIDENT_SPLIT
            $this->recalculate($source, $actor);

            $this->logAfterCommit(AuditEvent::INCIDENT_SPLIT, $source, $this->changeProperties(
                $source, $new, $alerts, $before, null, $reason, $case,
            ), $actor);

            return $new;
        });
    }

    /**
     * Wireframe 07 "Move selected to…": the selected alerts join the target; both sides are
     * recalculated. A source left with no alerts is marked merged into the target, where they went.
     *
     * @param  list<int>  $alertIds
     * @return bool whether the source was emptied and merged
     */
    public function move(Incident $source, Incident $target, array $alertIds, string $reason, User $actor): bool
    {
        return DB::transaction(function () use ($source, $target, $alertIds, $reason, $actor) {
            $this->lockGroup($source->client_id);
            [$source, $target] = $this->lockPair($source, $target);
            $this->lockCases($source, $target, $actor);
            $alerts = $this->lockSelected($source, $alertIds);
            [$sourceBefore, $targetBefore] = [$source->severity, $target->severity];

            $this->relink($alerts, $target);
            $this->recalculate($target, $actor);
            $emptied = ! $source->alerts()->where('status', 'linked')->exists();
            $emptied ? $this->markMerged($source, $target, $actor, $reason) : $this->recalculate($source, $actor);

            $this->logAfterCommit(AuditEvent::ALERTS_MOVED, $source, $this->changeProperties(
                $source, $target, $alerts, $sourceBefore, $targetBefore, $reason,
            ) + ['source_merged' => $emptied], $actor);

            return $emptied;
        });
    }

    /**
     * Wireframe 07 "Merge whole group into…": every alert joins the target, and this incident and
     * its case become merged (decision D-3), so the client is left with one case, not two.
     */
    public function merge(Incident $source, Incident $target, string $reason, User $actor): void
    {
        DB::transaction(function () use ($source, $target, $reason, $actor) {
            $this->lockGroup($source->client_id);
            [$source, $target] = $this->lockPair($source, $target);
            $this->lockCases($source, $target, $actor);
            $alerts = Alert::where('incident_id', $source->id)->where('status', 'linked')->orderBy('id')->lockForUpdate()->get();
            $targetBefore = $target->severity;

            $this->relink($alerts, $target);
            $this->recalculate($target, $actor);
            $this->markMerged($source, $target, $actor, $reason);

            $this->logAfterCommit(AuditEvent::INCIDENT_MERGED, $source, $this->changeProperties(
                $source, $target, $alerts, null, $targetBefore, $reason,
            ), $actor);
        });
    }

    /**
     * Link alerts to an open incident under the rule that grouped them, then recalculate it.
     *
     * @param  Collection<int, Alert>  $alerts
     */
    public function attach(Incident $incident, Collection $alerts, RuleCode $rule): void
    {
        foreach ($alerts as $alert) {
            $alert->forceFill([
                'status' => 'linked',
                'incident_id' => $incident->id,
                'correlation_rule' => $rule,
            ])->save();
        }

        $this->recalculate($incident);
    }

    /**
     * Severity = the highest linked alert, raised to R2's escalation level when the incident holds
     * a successful login that joined a brute force (FR-5). The case follows the incident.
     * $actor: the triage user whose change caused this, so the case's severity change is logged.
     */
    public function recalculate(Incident $incident, ?User $actor = null): void
    {
        // Aggregates, not the alerts themselves: this runs for every alert that joins, and a flood can
        // put thousands of them in one incident (finding F-11).
        $linked = fn () => $incident->alerts()->where('status', 'linked')->toBase();
        $seen = $linked()->selectRaw('MIN(detected_at) AS first_seen, MAX(detected_at) AS last_seen')->first();
        if ($seen->first_seen === null) {
            return;
        }

        $severity = $this->highest($linked()->distinct()->pluck('severity')->map(fn (string $s) => AlertSeverity::from($s))->all());

        $escalated = $linked()->where('event_type', AlertEventType::AuthSuccess->value)->where('correlation_rule', RuleCode::R2->value)->exists();
        $floor = $escalated ? CorrelationRule::where('code', RuleCode::R2->value)->first()?->escalate_to : null;
        if ($floor !== null) {
            $severity = $this->highest([$severity, $floor]);
        }

        $incident->forceFill([
            'severity' => $severity,
            'first_seen_at' => $seen->first_seen,
            'last_seen_at' => $seen->last_seen,
        ])->save();

        $this->followSeverity($incident, $severity, $actor);
    }

    /**
     * The case takes the incident's new severity, unless the IT Manager set it by hand (D-6). When
     * the severity really changes on a case still being worked, its targets are worked out again
     * from the timer start with the new severity (CaseService::refreshTargets).
     *
     * Review finding F3: the case row is read FOR UPDATE, so the lock-free target monitor cannot set
     * a near/breach flag between this read and the save; its compare-and-set then sees the new due
     * time and changes nothing. Running targets restart with flag none and the monitor judges them again.
     * When a triage user caused the change, CASE_SEVERITY_CHANGED is logged as automatic (I-1).
     */
    private function followSeverity(Incident $incident, AlertSeverity $severity, ?User $actor = null): void
    {
        $case = $this->lockCase($incident);
        if ($case === null || $case->severity_manual || $case->severity === $severity) {
            return;
        }

        $from = $case->severity;
        $case->forceFill(['severity' => $severity]);
        if (in_array($case->status, [CaseStatus::Open, CaseStatus::InProgress], true)) {
            $this->cases()->refreshTargets($case);
        }
        $case->save();

        // FR-10: every severity change reaches the case trail, including correlation's own
        // (e.g. the R2 escalation). With no person behind it, the row records "caused_by: correlation".
        $stamp = fn ($t) => $t?->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i').($t ? ' MYT' : '');
        $this->logAfterCommit(AuditEvent::CASE_SEVERITY_CHANGED, $case, [
            'client_id' => $case->client_id,
            'case' => $case->reference(),
            'automatic' => true,
            'caused_by' => $actor === null ? 'correlation' : 'triage',
            'severity' => ['from' => $from->value, 'to' => $severity->value],
            'incident' => $incident->reference(),
            'ack_due_at' => $stamp($case->ack_due_at),
            'resolve_due_at' => $stamp($case->resolve_due_at),
        ], $actor);
    }

    /**
     * Every alert left the incident as a false positive (decision D-3): the incident and its case
     * are dismissed, never deleted. Severity stays at its last value as a record. The case ends
     * through CaseService::endByTriage, which checks status and assignee and logs CASE_DISMISSED.
     */
    public function dismiss(Incident $incident, User $actor, array $context = []): void
    {
        $incident->forceFill(['status' => IncidentStatus::Dismissed])->save();
        $case = $this->lockCase($incident);
        if ($case !== null) {
            $this->cases()->endByTriage($case, CaseStatus::Dismissed, $actor, ['incident' => $incident->reference()] + $context);
        }
    }

    /** @return array{0: Incident, 1: IncidentCase} */
    private function create(RuleCode $rule, string $title, ?int $clientId, Collection $alerts): array
    {
        $first = $alerts->sortBy('detected_at')->first();
        // Born with the highest alert severity (FR-5), so opening a case is not logged as a severity change.
        $severity = $this->highest($alerts->pluck('severity')->all());

        $incident = new Incident(['title' => Str::limit($title, 197)]);
        $incident->forceFill([
            'client_id' => $clientId,
            'rule' => $rule,
            'severity' => $severity,
            'status' => IncidentStatus::Open,
            'first_seen_at' => $first->detected_at,
            'last_seen_at' => $first->detected_at,
        ])->save();

        $now = now();
        $case = new IncidentCase;
        $case->forceFill([
            'incident_id' => $incident->id,
            'client_id' => $clientId,
            'title' => $incident->title,
            'severity' => $severity,
            'status' => CaseStatus::Open,
            'opened_at' => $now,
            'timers_started_at' => $now,
        ]);
        $this->setInitialTargets($case);
        $case->save();

        return [$incident, $case];
    }

    /**
     * FR-9 / Figure 3.27: the timers start when the case opens, with the targets for its severity
     * and client at that moment (internal cases use the defaults). The units are stored with the
     * due times because later target changes apply to new cases only.
     */
    private function setInitialTargets(IncidentCase $case): void
    {
        $due = $this->targets->dueTimes($case, $case->timerStart());

        $case->forceFill([
            'ack_due_at' => $due['ack'],
            'resolve_due_at' => $due['resolve'],
            'ack_unit' => $due['ack_unit'],
            'resolve_unit' => $due['resolve_unit'],
        ]);
    }

    /** Re-read the incident under lock; refuse the change if it is no longer open. */
    private function lockOpen(Incident $incident, string $key): Incident
    {
        $locked = Incident::whereKey($incident->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== IncidentStatus::Open) {
            throw ValidationException::withMessages([$key => "{$locked->reference()} is {$locked->status->value}, not open. Nothing was changed."]);
        }

        return $locked;
    }

    /** Both incidents locked in id order, so two analysts working on the same pair cannot deadlock. */
    private function lockPair(Incident $source, Incident $target): array
    {
        $first = min($source->id, $target->id) === $source->id ? 'source' : 'target';
        if ($first === 'source') {
            $source = $this->lockOpen($source, 'incident');
            $target = $this->lockOpen($target, 'target_id');
        } else {
            $target = $this->lockOpen($target, 'target_id');
            $source = $this->lockOpen($source, 'incident');
        }

        return [$source, $target];
    }

    /**
     * The selected alerts, locked; every one must be a linked alert of this incident.
     *
     * @param  list<int>  $alertIds
     * @return Collection<int, Alert>
     */
    private function lockSelected(Incident $source, array $alertIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $alertIds)));
        $alerts = $ids === [] ? collect() : Alert::whereIn('id', $ids)
            ->where('incident_id', $source->id)->where('status', 'linked')
            ->orderBy('id')->lockForUpdate()->get();

        if ($ids === [] || $alerts->count() !== count($ids)) {
            throw ValidationException::withMessages(['alerts' => "Select one or more alerts of {$source->reference()}. Nothing was changed."]);
        }

        return $alerts;
    }

    /**
     * Alerts change incident but keep the rule that grouped them (and so the R2 floor goes with
     * an escalated successful login).
     *
     * @param  Collection<int, Alert>  $alerts
     */
    private function relink(Collection $alerts, Incident $to): void
    {
        foreach ($alerts as $alert) {
            $alert->forceFill(['incident_id' => $to->id])->save();
        }
    }

    private function markMerged(Incident $source, Incident $target, User $actor, string $reason): void
    {
        $source->forceFill(['status' => IncidentStatus::Merged, 'merged_into_id' => $target->id])->save();
        $case = $this->lockCase($source);
        if ($case !== null) {
            $this->cases()->endByTriage($case, CaseStatus::Merged, $actor, [
                'merged_into' => IncidentCase::where('incident_id', $target->id)->first()?->reference(),
                'incident' => ['from' => $source->reference(), 'to' => $target->reference()],
                'reason' => $reason,
            ]);
        }
    }

    /** The case of this incident, row-locked (after the client lock and the incident, the triage order). */
    public function lockCase(Incident $incident): ?IncidentCase
    {
        return IncidentCase::where('incident_id', $incident->id)->lockForUpdate()->first();
    }

    /**
     * Move and merge: lock both cases (in incident order, like lockPair), then check them. The source
     * case must pass guardTriage in full; the target only gains alerts, so it just must not be under review.
     */
    private function lockCases(Incident $source, Incident $target, User $actor): void
    {
        if ($source->id < $target->id) {
            [$sourceCase, $targetCase] = [$this->lockCase($source), $this->lockCase($target)];
        } else {
            [$targetCase, $sourceCase] = [$this->lockCase($target), $this->lockCase($source)];
        }
        $this->cases()->guardTriage($sourceCase, $actor, 'incident');
        $this->cases()->guardTriage($targetCase, $actor, 'target_id', checkAssignee: false);
    }

    /** Resolved lazily: CaseService depends on this service. */
    private function cases(): CaseService
    {
        return app(CaseService::class);
    }

    /** What the activity log records for split, move and merge: alert ids, from/to references and severities. */
    private function changeProperties(Incident $source, Incident $target, Collection $alerts, ?AlertSeverity $sourceBefore, ?AlertSeverity $targetBefore, string $reason, ?IncidentCase $targetCase = null): array
    {
        $properties = [
            'client_id' => $source->client_id,
            'alerts' => $alerts->pluck('id')->sort()->values()->all(),
            'incident' => ['from' => $source->reference(), 'to' => $target->reference()],
            'case' => [
                'from' => IncidentCase::where('incident_id', $source->id)->first()?->reference(),
                'to' => ($targetCase ?? IncidentCase::where('incident_id', $target->id)->first())?->reference(),
            ],
        ];
        if ($sourceBefore !== null) {
            $properties['source_severity'] = ['from' => $sourceBefore->value, 'to' => $source->fresh()->severity->value];
        }
        if ($targetBefore !== null) {
            $properties['target_severity'] = ['from' => $targetBefore->value, 'to' => $target->fresh()->severity->value];
        } else {
            $properties['target_severity'] = $target->fresh()->severity->value;
        }

        return $properties + ['reason' => $reason];
    }

    /** The highest of these severities (also the merge preview on wireframe 07). @param list<AlertSeverity> $severities */
    public function highest(array $severities): AlertSeverity
    {
        $order = AlertSeverity::cases(); // low, medium, high, critical

        return collect($severities)->sortBy(fn (AlertSeverity $s) => array_search($s, $order, true))->last();
    }
}
