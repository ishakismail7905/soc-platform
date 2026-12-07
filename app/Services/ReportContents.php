<?php

namespace App\Services;

use App\Enums\AlertEventType;
use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\ReportType;
use App\Enums\TargetFlag;
use App\Models\Alert;
use App\Models\Client;
use App\Models\IncidentCase;
use App\Support\CaseTimeline;
use App\Support\PortalCase;
use App\Support\ReportPeriod;
use App\Support\ReportSpec;
use Illuminate\Database\Eloquent\Builder;

/**
 * What goes into each report (FR-16). Who may ask for it is settled before this runs
 * (ReportSpec::allowedFor); a scheduled run has no user, so nothing here depends on one.
 *
 * The monthly client report gets PortalCase objects and totals only (FR-14): no model, internal
 * title, note, name, asset, IP or other client can reach its template. Definitions are shared with
 * the dashboards (DashboardMetrics) and the portal (ClientPortal), so the numbers agree.
 */
class ReportContents
{
    /** Rows listed per table. A longer list says how many there are in total. */
    public const MAX_ROWS = 200;

    private const INTERNAL = 'Internal (SOC Platform)';

    public function __construct(private ClientPortal $portal) {}

    /** @return array<string, mixed> */
    public function for(ReportSpec $spec): array
    {
        return match ($spec->type) {
            ReportType::Incident => $this->incident($spec->case),
            ReportType::MonthlyClient => $this->monthlyClient($spec->client, $spec->period),
            ReportType::Daily, ReportType::Weekly => $this->summary($spec->period),
        };
    }

    /** One case, for staff: the full timeline, linked alerts, targets and resolution. No raw logs. */
    private function incident(IncidentCase $case): array
    {
        $alerts = Alert::where('incident_id', $case->incident_id)->where('client_id', $case->client_id)->where('status', 'linked');

        return [
            'case' => $case->loadMissing(['client', 'incident', 'assignee', 'assignedBy', 'resolvedBy', 'closedBy']),
            'alertsTotal' => (clone $alerts)->count(),
            'alerts' => $alerts->orderBy('detected_at')->orderBy('id')->limit(self::MAX_ROWS)
                ->get(['id', 'detected_at', 'title', 'asset', 'source_ip', 'severity']),
            'timeline' => CaseTimeline::for($case)->reverse()->values(),
            'evidence' => $case->evidence()->with('user:id,name')->orderBy('id')->get(),
        ];
    }

    private function monthlyClient(Client $client, ReportPeriod $period): array
    {
        $cases = fn () => $this->portal->casesOf($client);
        $alerts = fn () => Alert::where('client_id', $client->id);
        $opened = $this->within($cases(), 'cases.opened_at', $period);
        $resolved = $this->within($cases(), 'cases.resolved_at', $period);
        $listed = $cases()->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $this->within($q, 'cases.opened_at', $period))
            ->orWhere(fn (Builder $q) => $this->within($q, 'cases.resolved_at', $period)));

        return [
            'clientName' => $client->name,
            'opened' => (clone $opened)->count(),
            'resolved' => (clone $resolved)->count(),
            'severity' => $this->bySeverity($opened),
            'targets' => ClientPortal::targets($resolved),
            'alerts' => $this->within($alerts(), 'alerts.received_at', $period)->count(),
            'alertsBefore' => $this->within($alerts(), 'alerts.received_at', $period->previous())->count(),
            'trend' => $this->trend($period, $alerts, $cases),
            'casesTotal' => (clone $listed)->count(),
            'cases' => PortalCase::collect($listed->orderByDesc('opened_at')->orderByDesc('id')->limit(self::MAX_ROWS)->get()),
        ] + $this->responseTimes($opened);
    }

    /** Daily and weekly: every client and the platform's own (internal) alerts and cases. */
    private function summary(ReportPeriod $period): array
    {
        $alerts = $this->within(Alert::query(), 'alerts.received_at', $period);
        $opened = $this->within(IncidentCase::query(), 'cases.opened_at', $period);
        $resolved = $this->within(IncidentCase::query(), 'cases.resolved_at', $period);
        $active = IncidentCase::query()->whereIn('cases.status', [CaseStatus::Open->value, CaseStatus::InProgress->value]);

        $eventTypes = array_map(
            fn (array $row) => ['label' => AlertEventType::tryFrom($row['label'])?->label() ?? $row['label'], 'count' => $row['count']],
            DashboardMetrics::top(clone $alerts, 'alerts.event_type'),
        );

        return [
            'alerts' => (clone $alerts)->count(),
            'incidents' => (clone $alerts)->distinct()->count('alerts.incident_id'),
            'opened' => (clone $opened)->count(),
            'resolved' => (clone $resolved)->count(),
            'closed' => $this->within(IncidentCase::query(), 'cases.closed_at', $period)->count(),
            'severity' => $this->bySeverity($opened),
            'activeNow' => $this->bySeverity($active),
            'ackTargets' => $this->targetFlags($opened, 'cases.ack_flag'),
            'resolveTargets' => $this->targetFlags($opened, 'cases.resolve_flag'),
            'trend' => $this->trend($period, fn () => Alert::query(), fn () => IncidentCase::query()),
            'clients' => $this->perClient($alerts, $opened, $resolved),
            'top' => [
                'Source IPs' => DashboardMetrics::top((clone $alerts)->whereNotNull('alerts.source_ip'), 'alerts.source_ip'),
                'Event types' => $eventTypes,
                'Assets' => DashboardMetrics::top((clone $alerts)->whereNotNull('alerts.asset'), 'alerts.asset'),
            ],
            'casesTotal' => (clone $opened)->count(),
            'cases' => (clone $opened)->with(['client:id,name', 'assignee:id,name'])
                ->orderByRaw("field(cases.severity, 'critical', 'high', 'medium', 'low')")->orderBy('cases.opened_at')->orderBy('cases.id')
                ->limit(self::MAX_ROWS)->get(),
        ] + $this->responseTimes($opened);
    }

    private function within(Builder $query, string $column, ReportPeriod $period): Builder
    {
        return $query->where($column, '>=', $period->start)->where($column, '<', $period->end);
    }

    /** @return array{critical: int, high: int, medium: int, low: int} */
    private function bySeverity(Builder $cases): array
    {
        $counts = (clone $cases)->selectRaw('cases.severity, count(*) as n')->groupBy('cases.severity')->toBase()->pluck('n', 'severity');

        $out = [];
        foreach ([AlertSeverity::Critical, AlertSeverity::High, AlertSeverity::Medium, AlertSeverity::Low] as $severity) {
            $out[$severity->value] = (int) ($counts[$severity->value] ?? 0);
        }

        return $out;
    }

    /** @return array{mtta: string, mttr: string} */
    private function responseTimes(Builder $opened): array
    {
        $row = (clone $opened)->selectRaw(DashboardMetrics::meanSql('1 = 1'))->toBase()->first();

        return [
            'mtta' => DashboardMetrics::duration($row->mtta === null ? null : (float) $row->mtta),
            'mttr' => DashboardMetrics::duration($row->mttr === null ? null : (float) $row->mttr),
        ];
    }

    /** @return array{met: int, breached: int} */
    private function targetFlags(Builder $cases, string $column): array
    {
        return [
            'met' => (clone $cases)->where($column, TargetFlag::Met)->count(),
            'breached' => (clone $cases)->where($column, TargetFlag::Breached)->count(),
        ];
    }

    /** @return list<array{label: string, alerts: int, cases: int}> */
    private function trend(ReportPeriod $period, \Closure $alerts, \Closure $cases): array
    {
        return array_map(fn (array $step) => [
            'label' => $step['label'],
            'alerts' => $alerts()->where('alerts.received_at', '>=', $step['start'])->where('alerts.received_at', '<', $step['end'])->count(),
            'cases' => $cases()->where('cases.opened_at', '>=', $step['start'])->where('cases.opened_at', '<', $step['end'])->count(),
        ], $period->steps());
    }

    /** Clients with any activity in the period, by name; the platform's own alerts last. @return list<array{name: string, alerts: int, opened: int, resolved: int}> */
    private function perClient(Builder $alerts, Builder $opened, Builder $resolved): array
    {
        // Key 0 stands for "no client" (the platform's own alerts and cases).
        $count = fn (Builder $query, string $column) => (clone $query)->selectRaw("ifnull({$column}, 0) as client, count(*) as n")->groupBy('client')->toBase()->pluck('n', 'client');
        $counts = [
            'alerts' => $count($alerts, 'alerts.client_id'),
            'opened' => $count($opened, 'cases.client_id'),
            'resolved' => $count($resolved, 'cases.client_id'),
        ];

        $ids = collect($counts)->flatMap(fn ($rows) => $rows->keys())->unique();
        $names = Client::whereKey($ids->all())->orderBy('name')->pluck('name', 'id')->all();
        if ($ids->contains(0)) {
            $names[0] = self::INTERNAL;
        }

        $rows = [];
        foreach ($names as $id => $name) {
            $rows[] = ['name' => $name] + array_map(fn ($n) => (int) ($n[$id] ?? 0), $counts);
        }

        return $rows;
    }
}
