<?php

namespace App\Http\Controllers;

use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Http\Requests\ClosedCaseFilterRequest;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\IncidentCase;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Support\AuditDetail;
use App\Support\AuditEvent;
use App\Support\CaseTimeline;
use App\Support\CsvSafe;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Closed Cases for the Auditor (wireframe 21, Table 3.2: "Read-only audit trail and closed cases",
 * export "Audit trail extracts"). Nothing here changes a case and no change control is rendered.
 */
class ClosedCaseController extends Controller
{
    use AuthorizesRequests;

    /** A target counts as breached if the flag says so or the time it was met came after its due time. */
    private const ACK_BREACHED = "(cases.ack_flag = 'breached' or (cases.ack_due_at is not null and cases.acknowledged_at > cases.ack_due_at))";

    private const RESOLVE_BREACHED = "(cases.resolve_flag = 'breached' or (cases.resolve_due_at is not null and cases.resolved_at > cases.resolve_due_at))";

    public function __construct(private ActivityLogger $logger) {}

    public function index(ClosedCaseFilterRequest $request): View
    {
        $filters = $request->validated();
        $user = $request->user();
        $period = $filters['closed'] ?? '90';

        $cases = $this->closed($request)
            ->with(['client:id,name,code', 'closedBy:id,name'])
            ->when($period !== 'all', fn (Builder $q) => $q->where('closed_at', '>=', now()->subDays((int) $period)))
            ->when($filters['client_id'] ?? null, fn (Builder $q, $id) => $q->where('client_id', $id))
            ->when($filters['severity'] ?? null, fn (Builder $q, $s) => $q->where('severity', $s))
            ->when(($filters['target'] ?? null) === 'breached', fn (Builder $q) => $q->whereRaw('('.self::ACK_BREACHED.' or '.self::RESOLVE_BREACHED.')'))
            ->when(($filters['target'] ?? null) === 'met', fn (Builder $q) => $q->whereNotNull('ack_due_at')->whereNotNull('resolve_due_at')
                ->whereRaw('not ('.self::ACK_BREACHED.' or '.self::RESOLVE_BREACHED.')'))
            ->when($filters['q'] ?? null, function (Builder $q, string $term) {
                $id = preg_match('/^(CASE-)?([1-9][0-9]{0,17})$/i', trim($term), $m) ? (int) $m[2] : null;
                $q->where(fn (Builder $q) => $q->where('title', 'like', '%'.addcslashes($term, '%_\\').'%')
                    ->when($id, fn (Builder $q) => $q->orWhere('cases.id', $id)));
            })
            ->orderByDesc('closed_at')->orderByDesc('id')
            ->paginate(25)->withQueryString();

        $selected = $request->query('case') === null ? null : $this->selectedCase($request, $request->query('case'));
        if ($selected !== null) {
            $selected->load(['client:id,name', 'clientNotifiedBy:id,name']);
        }

        return view('cases.closed', [
            'cases' => $cases,
            'filters' => $filters,
            'period' => $period,
            'clients' => Client::visibleTo($user)->orderBy('name')->get(['id', 'name']),
            'severities' => AlertSeverity::cases(),
            'targetsFor' => fn (IncidentCase $case) => self::targets($case),
            'selected' => $selected,
            'timeline' => $selected ? CaseTimeline::for($selected) : collect(),
            'trail' => $selected ? CaseTimeline::auditTrail($selected) : collect(),
        ]);
    }

    /**
     * "Export extract (CSV)": the selected case's audit trail, frozen at the newest row when asked
     * for and logged as EXPORT before anything is sent (the Sprint 1 export pattern).
     */
    public function export(Request $request): StreamedResponse
    {
        $case = $this->selectedCase($request, $request->query('case'));
        $query = ActivityLog::where('subject_type', $case->getMorphClass())->where('subject_id', $case->id);

        $lastId = (int) (clone $query)->max('id');
        $rows = (clone $query)->where('id', '<=', $lastId)->count();

        $this->logger->log(AuditEvent::AUDIT_EXPORTED, $case, [
            'client_id' => $case->client_id,
            'type' => 'case_audit_trail',
            'case' => $case->reference(),
            'filters' => ['case' => $case->id],
            'row_count' => $rows,
        ]);

        $people = User::get(['id', 'name', 'email'])->keyBy('id');
        $codes = Client::pluck('code', 'id');
        $reference = $case->reference();

        return response()->streamDownload(function () use ($query, $lastId, $people, $codes, $reference) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'occurred_at', 'case', 'user_name', 'user_email', 'role', 'client', 'event', 'change', 'ip_address', 'properties', 'hash'], ',', '"', '');

            foreach ($query->where('id', '<=', $lastId)->lazyById(500) as $log) {
                $person = $log->user_id ? $people->get($log->user_id) : null;
                fputcsv($out, array_map([CsvSafe::class, 'cell'], [
                    $log->id,
                    $log->occurred_at?->format('Y-m-d H:i:s'),
                    $reference,
                    $person?->name ?? ($log->user_id ? '' : 'System'),
                    $person?->email ?? '',
                    $log->role,
                    $log->client_id ? ($codes[$log->client_id] ?? '') : '',
                    $log->event,
                    AuditDetail::summarise($log),
                    $log->ip_address,
                    $log->getRawOriginal('properties'),
                    $log->hash,
                ]), ',', '"', '');
            }

            fclose($out);
        }, strtolower($reference).'-audit-trail-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** "Both met", "Resolve breached", "Ack breached", "Both breached" or "No target". */
    public static function targets(IncidentCase $case): string
    {
        if ($case->ack_due_at === null || $case->resolve_due_at === null) {
            return 'No target';
        }
        $ack = $case->ack_flag?->value === 'breached' || ($case->acknowledged_at !== null && $case->acknowledged_at->greaterThan($case->ack_due_at));
        $resolve = $case->resolve_flag?->value === 'breached' || ($case->resolved_at !== null && $case->resolved_at->greaterThan($case->resolve_due_at));

        return match (true) {
            $ack && $resolve => 'Both breached',
            $ack => 'Ack breached',
            $resolve => 'Resolve breached',
            default => 'Both met',
        };
    }

    private function closed(Request $request): Builder
    {
        return IncidentCase::visibleTo($request->user())->where('status', CaseStatus::Closed->value);
    }

    /** The scoped lookup: a missing, foreign or not-closed case is the same 403. */
    private function selectedCase(Request $request, mixed $id): IncidentCase
    {
        abort_unless(is_string($id) && ctype_digit($id), 403);
        $case = $this->closed($request)->find($id) ?? abort(403);
        $this->authorize('view', $case);

        return $case;
    }
}
