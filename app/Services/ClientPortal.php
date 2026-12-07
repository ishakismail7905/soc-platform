<?php

namespace App\Services;

use App\Enums\CaseStatus;
use App\Enums\ReportType;
use App\Enums\TargetFlag;
use App\Models\CaseComment;
use App\Models\Client;
use App\Models\IncidentCase;
use App\Models\Report;
use App\Models\User;
use App\Support\PortalCase;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** Everything the client portal reads (wireframe 17, FR-14), always through casesFor(). */
class ClientPortal
{
    /** Merged and Dismissed are internal triage outcomes; a status added later stays hidden until listed. */
    public const STATUSES = [CaseStatus::Open, CaseStatus::InProgress, CaseStatus::Resolved, CaseStatus::Closed];

    /** The cases a viewer may see: the shared client scope, minus internal, merged and dismissed cases. */
    public function casesFor(User $user): Builder
    {
        return self::shown(IncidentCase::visibleTo($user));
    }

    /** The same cases for one client, whoever is asking: the monthly client report (FR-16). */
    public function casesOf(Client $client): Builder
    {
        return self::shown(IncidentCase::query()->where('cases.client_id', $client->id));
    }

    private static function shown(Builder $cases): Builder
    {
        return $cases->whereNotNull('cases.client_id')->whereIn('cases.status', self::STATUSES);
    }

    /** Whether the case's own client can see it at all. */
    public static function shows(IncidentCase $case): bool
    {
        return $case->client_id !== null && in_array($case->status, self::STATUSES, true);
    }

    /** @return LengthAwarePaginator<int, PortalCase> */
    public function list(User $user): LengthAwarePaginator
    {
        $page = $this->casesFor($user)->orderByDesc('opened_at')->orderByDesc('id')->paginate(25);

        return $page->setCollection(PortalCase::collect($page->getCollection()));
    }

    /**
     * "Response targets met": of the cases resolved this month (MYT) that had both targets, the
     * share where the acknowledgement and the resolution were both in time. Null when there are none.
     *
     * @return array{open: int, resolved: int, targetsMet: ?int}
     */
    public function tiles(User $user): array
    {
        $start = now()->setTimezone(config('app.timezone'))->startOfMonth();
        $resolved = $this->casesFor($user)->where('resolved_at', '>=', $start)->where('resolved_at', '<', $start->copy()->addMonth());

        return [
            'open' => $this->casesFor($user)->whereIn('status', [CaseStatus::Open, CaseStatus::InProgress])->count(),
            'resolved' => $resolved->count(),
            'targetsMet' => self::targets($resolved)['percent'],
        ];
    }

    /**
     * Of the given resolved cases: how many had both targets judged, and how many met both.
     *
     * @return array{judged: int, met: int, percent: ?int}
     */
    public static function targets(Builder $resolved): array
    {
        $flags = [TargetFlag::Met, TargetFlag::Breached];
        $judged = (clone $resolved)->whereIn('ack_flag', $flags)->whereIn('resolve_flag', $flags)->count();
        $met = (clone $resolved)->where('ack_flag', TargetFlag::Met)->where('resolve_flag', TargetFlag::Met)->count();

        return ['judged' => $judged, 'met' => $met, 'percent' => $judged === 0 ? null : (int) round(100 * $met / $judged)];
    }

    /**
     * The viewer's monthly reports, newest month first. If a month was generated again, only the
     * newest file is listed. Plain values, not models: no staff name or file path reaches the page.
     *
     * @return list<array{id: int, client: string, month: string, generatedAt: Carbon}>
     */
    public function monthlyReports(User $user, int $limit = 60): array
    {
        $newest = Report::downloadableBy($user)->where('type', ReportType::MonthlyClient->value)
            ->groupBy('client_id', 'period_start')->selectRaw('max(id)');

        return Report::with('client:id,name')->whereIn('id', $newest)
            ->orderByDesc('period_start')->orderBy('client_id')->limit($limit)->get()
            ->map(fn (Report $report) => [
                'id' => $report->id,
                'client' => $report->scopeLabel(),
                'month' => $report->periodLabel(),
                'generatedAt' => $report->created_at->copy()->setTimezone(config('app.timezone')),
            ])->all();
    }

    /**
     * Comments on one case, oldest first. No names: the writer may since have moved to another client.
     *
     * @return list<array{at: Carbon, who: string, body: string}>
     */
    public function comments(IncidentCase $case, User $user): array
    {
        return $case->clientComments()->orderBy('id')->get()->map(fn (CaseComment $comment) => [
            'at' => $comment->created_at->copy()->setTimezone(config('app.timezone')),
            'who' => $comment->user_id === $user->id ? 'You' : 'A colleague',
            'body' => $comment->body,
        ])->all();
    }
}
