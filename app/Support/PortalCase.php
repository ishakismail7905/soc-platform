<?php

namespace App\Support;

use App\Enums\AlertEventType;
use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\IncidentCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A case as its client may see it (FR-14, wireframe 17). This is an allow-list: portal views and
 * the monthly client report get these fields and never the IncidentCase model, so a template
 * cannot leak the internal title, notes, analyst names, assets or IPs by accident.
 */
final readonly class PortalCase
{
    /** Status changes a client may see (D-2), with neutral labels. Every other log row is left out. */
    private const TIMELINE = [
        AuditEvent::CASE_ACKNOWLEDGED => 'Investigation started',
        // Returned by the IT Manager: the case is In Progress again. The review itself is internal.
        AuditEvent::CASE_RETURNED => 'Investigation started',
        AuditEvent::CASE_RESOLVED => 'Resolved',
        AuditEvent::CASE_CLOSED => 'Closed',
        AuditEvent::CASE_REOPENED => 'Reopened',
    ];

    /** @param  list<array{at: Carbon, label: string}>  $timeline  newest first */
    private function __construct(
        public int $id,
        public string $reference,
        public string $summary,
        public AlertSeverity $severity,
        public string $status,
        public Carbon $openedAt,
        public Carbon $lastUpdateAt,
        public ?string $resolutionSummary,
        public array $timeline,
    ) {}

    public static function for(IncidentCase $case): self
    {
        return self::collect(collect([$case]))->first();
    }

    /**
     * @param  Collection<int, IncidentCase>  $cases
     * @return Collection<int, self>
     */
    public static function collect(Collection $cases): Collection
    {
        $defaults = self::defaultSummaries($cases);
        // Only the event and its time are read: names and properties never leave the database.
        $changes = ActivityLog::where('subject_type', (new IncidentCase)->getMorphClass())
            ->whereIn('subject_id', $cases->pluck('id'))
            ->whereIn('event', array_keys(self::TIMELINE))
            ->orderByDesc('id')->get(['id', 'subject_id', 'event', 'occurred_at'])->groupBy('subject_id');

        return $cases->map(function (IncidentCase $case) use ($defaults, $changes) {
            $timeline = ($changes[$case->id] ?? collect())
                ->map(fn (ActivityLog $log) => ['at' => self::local($log->occurred_at), 'label' => self::TIMELINE[$log->event]])
                ->push(['at' => self::local($case->opened_at), 'label' => 'Incident opened'])
                ->values()->all();

            return new self(
                id: $case->id,
                reference: $case->reference(),
                summary: self::withoutIps($case->client_summary) ?? $defaults[$case->id],
                severity: $case->severity,
                status: $case->status->label(),
                openedAt: self::local($case->opened_at),
                lastUpdateAt: $timeline[0]['at'],
                // After a return or reopen the old text stays on the case, but it no longer holds.
                resolutionSummary: in_array($case->status, [CaseStatus::Resolved, CaseStatus::Closed], true) ? self::withoutIps($case->resolution_summary) : null,
                timeline: $timeline,
            );
        })->values();
    }

    /** What the client reads when nobody has written a summary (D-1). */
    public static function defaultSummary(IncidentCase $case): string
    {
        return self::defaultSummaries(collect([$case]))[$case->id];
    }

    /**
     * A neutral sentence from the most common event type among the incident's linked alerts
     * (on a tie, the type seen first).
     *
     * @return array<int, string> by case id
     */
    private static function defaultSummaries(Collection $cases): array
    {
        $dominant = Alert::whereIn('incident_id', $cases->pluck('incident_id'))->where('status', 'linked')
            ->selectRaw('incident_id, event_type, count(*) as n, min(id) as first_id')
            ->groupBy('incident_id', 'event_type')
            ->orderByDesc('n')->orderBy('first_id')
            ->get()->unique('incident_id')->pluck('event_type', 'incident_id');

        return $cases->mapWithKeys(fn (IncidentCase $case) => [$case->id => match ($dominant[$case->incident_id] ?? null) {
            AlertEventType::AuthFailure, AlertEventType::AuthSuccess => 'Suspicious login activity detected',
            AlertEventType::Malware => 'Malware detected on a system',
            AlertEventType::WebAttack => 'Attack attempt against a web application',
            AlertEventType::PortScan => 'Network scanning detected',
            AlertEventType::Availability => 'Service availability issue',
            AlertEventType::FirewallBlock => 'Blocked suspicious connection',
            AlertEventType::PolicyViolation => 'Security policy violation',
            default => 'Security event under review',
        }])->all();
    }

    /** Staff write these texts by hand; the portal promises no IP addresses, so any that slip in are masked. */
    private static function withoutIps(?string $text): ?string
    {
        return $text === null ? null : preg_replace_callback(
            '~(?<![\w.:])(?:\d{1,3}(?:\.\d{1,3}){3}(?:(?:/|:)\d{1,5})?|[0-9a-f]*:[0-9a-f:]*:[0-9a-f.:]*[0-9a-f](?:/\d{1,3})?|[0-9a-f:]+::(?:/\d{1,3})?)(?![\w:])~i',
            function (array $m) {
                $bare = explode('/', $m[0])[0];
                $isIp = filter_var($bare, FILTER_VALIDATE_IP) || filter_var(preg_replace('/:\d+$/', '', $bare), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);

                return $isIp ? '[IP address]' : $m[0];
            }, $text);
    }

    private static function local(Carbon $time): Carbon
    {
        return $time->copy()->setTimezone(config('app.timezone'));
    }
}
