<?php

namespace App\Services;

use App\Enums\AlertEventType;
use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Models\User;
use App\Support\EscalationBanner;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Every number on the internal dashboards (FR-15, Plan 5 Task 1).
 *
 * Each query starts from the shared visibleTo scope (FR-14), so a dashboard cannot count another
 * client's alerts or cases. The optional client filter ("Client: All" chip, D-6) only narrows that
 * scope further: a client the user cannot see matches nothing rather than widening anything.
 * Counting is done in SQL (grouped counts and averages), never by loading rows into PHP (NFR-4).
 *
 * Definitions (D-5 and Plan 5 rulings):
 * - Open cases: status Open or In Progress.
 * - MTTA: mean of (acknowledged_at - timers_started_at); MTTR: mean of (resolved_at - timers_started_at);
 *   both over cases opened in the last 7 days, leaving out cases not yet acknowledged / resolved.
 *   timers_started_at is the open time, or the last reopen (reopening clears both times).
 * - Alerts (24 h): alerts received in the last 24 hours, and the distinct incidents those alerts joined.
 * - Alert volume: alerts received per hour (24 h) or per MYT calendar day (7 d), against incidents
 *   created in the same bucket (what correlation turned them into).
 * - Top lists: alerts received in the last 7 days.
 */
class DashboardMetrics
{
    public const TOP = 5;

    private readonly Carbon $now;

    public function __construct(
        private readonly User $user,
        private readonly ?int $clientId = null,
        ?CarbonInterface $now = null,
    ) {
        $this->now = Carbon::instance($now ?? now());
    }

    /** @return array{critical: int, high: int, medium: int, low: int, total: int} */
    public function openCasesBySeverity(): array
    {
        $counts = $this->activeCases()
            ->selectRaw('cases.severity, count(*) as n')->groupBy('cases.severity')
            ->toBase()->pluck('n', 'severity');

        $out = [];
        foreach ([AlertSeverity::Critical, AlertSeverity::High, AlertSeverity::Medium, AlertSeverity::Low] as $severity) {
            $out[$severity->value] = (int) ($counts[$severity->value] ?? 0);
        }

        return $out + ['total' => array_sum($out)];
    }

    /** Running targets at 75% or more ("near") and past due ("breached"), as the monitor flagged them. @return array{near: int, breached: int} */
    public function targetCounts(): array
    {
        $row = EscalationBanner::needingAttention($this->cases())
            ->selectRaw('count(*) as total')
            ->selectRaw('sum('.EscalationBanner::BREACHED_SQL.') as breached')
            ->toBase()->first();

        $breached = (int) $row->breached;

        return ['near' => (int) $row->total - $breached, 'breached' => $breached];
    }

    /** "Cases near or past response target": Critical and High first, then breached first. */
    public function casesNeedingAttention(int $limit = 10): Collection
    {
        return EscalationBanner::needingAttention($this->cases())
            ->with(['client:id,name', 'assignee:id,name'])
            ->orderByRaw("field(cases.severity, 'critical', 'high', 'medium', 'low')")
            ->orderByRaw('case when '.EscalationBanner::BREACHED_SQL.' then 0 else 1 end')
            ->orderBy('cases.id')
            ->limit($limit)
            ->get()->toBase();
    }

    /** @return array{alerts: int, incidents: int} */
    public function alertsLast24h(): array
    {
        $row = $this->alerts()
            ->where('alerts.received_at', '>', $this->now->copy()->subDay())
            ->where('alerts.received_at', '<=', $this->now)
            ->selectRaw('count(*) as alerts, count(distinct alerts.incident_id) as incidents')
            ->toBase()->first();

        return ['alerts' => (int) $row->alerts, 'incidents' => (int) $row->incidents];
    }

    /** MTTA and MTTR in seconds (null when no case qualifies). @return array{mtta: ?float, mttr: ?float} */
    public function responseTimes(): array
    {
        $row = $this->cases()->selectRaw(self::meanSql(), $this->meanBindings())->toBase()->first();

        return ['mtta' => self::seconds($row->mtta), 'mttr' => self::seconds($row->mttr)];
    }

    /**
     * Per SOC analyst the user can see (all of them for all-client roles; with a client filter,
     * the analysts of that client): open and in-progress cases, MTTA and MTTR over 7 days.
     * The case numbers come from the same scoped (and filtered) case query as everything else.
     *
     * @return list<array{id: int, name: string, open: int, in_progress: int, mtta: ?float, mttr: ?float}>
     */
    public function analystWorkload(): array
    {
        $clientIds = $this->clientId !== null ? [$this->clientId] : $this->user->accessibleClientIds();

        $analysts = User::query()
            ->where('role', Role::SocAnalyst->value)->where('is_active', true)
            ->when($clientIds !== null, fn (Builder $q) => $q->whereHas('clients', fn (Builder $c) => $c->whereIn('clients.id', $clientIds)))
            ->orderBy('name')->get(['id', 'name']);

        if ($analysts->isEmpty()) {
            return [];
        }

        $stats = $this->cases()
            ->whereIn('cases.assigned_to', $analysts->modelKeys())
            ->select('cases.assigned_to')
            ->selectRaw("sum(cases.status = 'open') as open_n, sum(cases.status = 'in_progress') as progress_n")
            ->selectRaw(self::meanSql(), $this->meanBindings())
            ->groupBy('cases.assigned_to')
            ->toBase()->get()->keyBy('assigned_to');

        return $analysts->map(function (User $analyst) use ($stats) {
            $row = $stats[$analyst->id] ?? null;

            return [
                'id' => $analyst->id,
                'name' => $analyst->name,
                'open' => (int) ($row->open_n ?? 0),
                'in_progress' => (int) ($row->progress_n ?? 0),
                'mtta' => self::seconds($row->mtta ?? null),
                'mttr' => self::seconds($row->mttr ?? null),
            ];
        })->values()->all();
    }

    /**
     * Raw alerts received against incidents created, per hour for '24h' (24 buckets ending with the
     * current hour) or per day for '7d' (7 buckets ending today). Oldest first.
     *
     * @return array{range: string, labels: list<string>, alerts: list<int>, incidents: list<int>}
     */
    public function alertVolume(string $range): array
    {
        $hourly = $range !== '7d';
        $start = $hourly ? $this->now->copy()->startOfHour()->subHours(23) : $this->now->copy()->startOfDay()->subDays(6);
        $format = $hourly ? '%Y-%m-%d %H' : '%Y-%m-%d';

        $count = fn (Builder $query, string $column) => $query
            ->where($column, '>=', $start)->where($column, '<=', $this->now)
            ->selectRaw("date_format({$column}, '{$format}') as bucket, count(*) as n")
            ->groupBy('bucket')->toBase()->pluck('n', 'bucket');

        $alerts = $count($this->alerts(), 'alerts.received_at');
        $incidents = $count($this->incidents(), 'incidents.created_at');

        $series = ['range' => $hourly ? '24h' : '7d', 'labels' => [], 'alerts' => [], 'incidents' => []];
        for ($i = 0, $n = $hourly ? 24 : 7; $i < $n; $i++) {
            $bucket = $hourly ? $start->copy()->addHours($i) : $start->copy()->addDays($i);
            $key = $bucket->format($hourly ? 'Y-m-d H' : 'Y-m-d');
            $series['labels'][] = $bucket->format($hourly ? 'H:00' : 'D j M');
            $series['alerts'][] = (int) ($alerts[$key] ?? 0);
            $series['incidents'][] = (int) ($incidents[$key] ?? 0);
        }

        return $series;
    }

    /** @return list<array{label: string, count: int}> */
    public function topSourceIps(): array
    {
        return self::top($this->recentAlerts()->whereNotNull('alerts.source_ip'), 'alerts.source_ip');
    }

    /** @return list<array{label: string, count: int}> */
    public function topEventTypes(): array
    {
        return array_map(
            fn (array $row) => ['label' => AlertEventType::tryFrom($row['label'])?->label() ?? $row['label']] + $row,
            self::top($this->recentAlerts(), 'alerts.event_type'),
        );
    }

    /** Internal platform alerts (no client) are left out: they belong to no client. @return list<array{label: string, count: int}> */
    public function topClients(): array
    {
        $rows = self::top($this->recentAlerts()->whereNotNull('alerts.client_id'), 'alerts.client_id');
        $names = Client::whereKey(array_column($rows, 'label'))->pluck('name', 'id');

        return array_map(fn (array $row) => ['label' => (string) ($names[$row['label']] ?? '—')] + $row, $rows);
    }

    /** @return list<array{label: string, count: int}> */
    public function topAssets(): array
    {
        return self::top($this->recentAlerts(), 'alerts.asset');
    }

    /*
     * My Workspace (wireframe 04): the signed-in analyst's own cases, still inside the client scope.
     */

    /** @return array{open: int, waiting: int, resolved_this_week: int, triage: int} */
    public function workspaceCounts(): array
    {
        $row = $this->myCases()
            ->selectRaw("sum(cases.status in ('open', 'in_progress')) as open_n")
            ->selectRaw("sum(cases.status = 'open' and cases.acknowledged_at is null) as waiting_n")
            ->selectRaw('sum(cases.resolved_at >= ?) as resolved_n', [$this->now->copy()->startOfWeek(CarbonInterface::MONDAY)])
            ->toBase()->first();

        return [
            'open' => (int) $row->open_n,
            'waiting' => (int) $row->waiting_n,
            'resolved_this_week' => (int) $row->resolved_n,
            'triage' => $this->triageQueue()->count(),
        ];
    }

    /** My open and in-progress cases, the running target first: acknowledgement while Open, then resolution. */
    public function myActiveCases(int $limit = 25): Collection
    {
        return $this->myCases()
            ->whereIn('cases.status', [CaseStatus::Open->value, CaseStatus::InProgress->value])
            ->with('client:id,name')
            ->orderByRaw("case when cases.status = 'open' and cases.acknowledged_at is null then cases.ack_due_at else cases.resolve_due_at end is null")
            ->orderByRaw("case when cases.status = 'open' and cases.acknowledged_at is null then cases.ack_due_at else cases.resolve_due_at end")
            ->orderByRaw("field(cases.severity, 'critical', 'high', 'medium', 'low')")
            ->orderBy('cases.id')
            ->limit($limit)
            ->get()->toBase();
    }

    /** New alerts of my clients that no correlation rule matched (status new, no incident). */
    public function triageQueue(): Builder
    {
        return $this->alerts()->where('alerts.status', 'new')->whereNull('alerts.incident_id');
    }

    private function myCases(): Builder
    {
        return $this->cases()->where('cases.assigned_to', $this->user->id);
    }

    /** "12 min", "6.4 h", "2.1 d"; "—" when there is nothing to average. */
    public static function duration(?float $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }

        $minutes = $seconds / 60;

        return match (true) {
            $minutes < 60 => ((int) round($minutes)).' min',
            $minutes < 48 * 60 => self::decimal($minutes / 60).' h',
            default => self::decimal($minutes / 1440).' d',
        };
    }

    /** Cases the user may see, narrowed to the filter client when one is set. */
    public function cases(): Builder
    {
        return $this->narrow(IncidentCase::visibleTo($this->user), 'cases.client_id');
    }

    public function alerts(): Builder
    {
        return $this->narrow(Alert::visibleTo($this->user), 'alerts.client_id');
    }

    public function incidents(): Builder
    {
        return $this->narrow(Incident::visibleTo($this->user), 'incidents.client_id');
    }

    private function activeCases(): Builder
    {
        return $this->cases()->whereIn('cases.status', [CaseStatus::Open->value, CaseStatus::InProgress->value]);
    }

    private function recentAlerts(): Builder
    {
        return $this->alerts()
            ->where('alerts.received_at', '>', $this->now->copy()->subDays(7))
            ->where('alerts.received_at', '<=', $this->now);
    }

    private function narrow(Builder $query, string $column): Builder
    {
        if ($this->clientId === null) {
            return $query;
        }

        // Defence in depth: the filter is validated when set, and checked again here.
        return $this->user->canAccessClient($this->clientId)
            ? $query->where($column, $this->clientId)
            : $query->whereRaw('0 = 1');
    }

    /** The most common values of a column, for the dashboards and the summary reports. @return list<array{label: string, count: int}> */
    public static function top(Builder $query, string $column): array
    {
        return $query->selectRaw("{$column} as label, count(*) as n")
            ->groupBy('label')->orderByDesc('n')->orderBy('label')->limit(self::TOP)
            ->toBase()->get()
            ->map(fn ($row) => ['label' => (string) $row->label, 'count' => (int) $row->n])
            ->all();
    }

    /**
     * MTTA and MTTR (the definition at the top of this class) over the cases matching $within,
     * which is fixed SQL, never input. Its bindings are needed twice. Shared with the reports.
     */
    public static function meanSql(string $within = 'cases.opened_at >= ?'): string
    {
        $start = 'coalesce(cases.timers_started_at, cases.opened_at)';

        return "avg(case when {$within} and cases.acknowledged_at is not null then timestampdiff(second, {$start}, cases.acknowledged_at) end) as mtta, "
            ."avg(case when {$within} and cases.resolved_at is not null then timestampdiff(second, {$start}, cases.resolved_at) end) as mttr";
    }

    private function meanBindings(): array
    {
        $since = $this->now->copy()->subDays(7);

        return [$since, $since];
    }

    private static function seconds(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }

    private static function decimal(float $value): string
    {
        $rounded = round($value, 1);

        return $rounded == floor($rounded) ? (string) (int) $rounded : number_format($rounded, 1);
    }
}
