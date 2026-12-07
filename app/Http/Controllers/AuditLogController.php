<?php

namespace App\Http\Controllers;

use App\Http\Requests\AuditLogFilterRequest;
use App\Http\Requests\CaseAuditFilterRequest;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Support\AuditEvent;
use App\Support\CsvSafe;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Activity log viewer and extract (wireframe 15, FR-10). Read-only: there is no route that changes a row. */
class AuditLogController extends Controller
{
    public function __construct(private ActivityLogger $logger) {}

    public function index(AuditLogFilterRequest $request): View
    {
        $filters = $request->validated();
        $logs = $this->filtered($filters)->orderByDesc('id')->paginate(50)->withQueryString();

        return view('audit.index', [
            'logs' => $logs,
            'people' => $this->peopleFor($logs->getCollection()),
            'clients' => Client::orderBy('name')->get(['id', 'name', 'code']),
            'users' => User::orderBy('name')->get(['id', 'name', 'email']),
            'events' => AuditEvent::all(),
            'filters' => $filters,
        ]);
    }

    /**
     * The case audit trail tab (wireframe 15, FR-10): the hash-chained log rows about cases, their
     * incidents and their response targets. Read-only, like the rest of the log.
     */
    public function cases(CaseAuditFilterRequest $request): View
    {
        $filters = $request->validated();
        $user = $request->user();
        $caseMorph = (new IncidentCase)->getMorphClass();
        $incidentMorph = (new Incident)->getMorphClass();

        $query = ActivityLog::query()
            ->where(fn (Builder $q) => $q->whereIn('event', AuditEvent::caseTrail())
                ->orWhere(fn (Builder $q) => $q->whereIn('event', [AuditEvent::AUDIT_EXPORTED, AuditEvent::SENSITIVE_VIEW, AuditEvent::REPORT_GENERATED, AuditEvent::REPORT_INTEGRITY_FAILED])->where('subject_type', $caseMorph)))
            ->when($filters['event'] ?? null, fn ($q, $event) => $q->where('event', $event))
            ->when($filters['client_id'] ?? null, fn ($q, $id) => $q->where('client_id', $id))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('occurred_at', '>=', Carbon::parse($d)->startOfDay()))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('occurred_at', '<=', Carbon::parse($d)->endOfDay()));

        if (($id = $request->caseId()) !== null) {
            // Same visibility rule as everywhere else; an unknown case simply matches nothing.
            $case = IncidentCase::visibleTo($user)->find($id);
            $query->where(fn (Builder $q) => $case === null ? $q->whereRaw('1 = 0') : $q
                ->where(fn ($q) => $q->where('subject_type', $caseMorph)->where('subject_id', $case->id))
                ->orWhere(fn ($q) => $q->where('subject_type', $incidentMorph)->where('subject_id', $case->incident_id))
                // False positives, moves and merges name the case in their properties.
                ->orWhereRaw("json_unquote(json_extract(properties, '$.case')) = ?", [$case->reference()])
                ->orWhereRaw("json_unquote(json_extract(properties, '$.case.from')) = ?", [$case->reference()])
                ->orWhereRaw("json_unquote(json_extract(properties, '$.case.to')) = ?", [$case->reference()]));
        }

        $logs = $query->orderByDesc('id')->paginate(50)->withQueryString();
        $page = $logs->getCollection();

        // The case each row is about, for the Case column: the subject, or the incident's case.
        $incidentCases = IncidentCase::whereIn('incident_id', $page->where('subject_type', $incidentMorph)->pluck('subject_id')->unique())
            ->pluck('id', 'incident_id');

        return view('audit.cases', [
            'logs' => $logs,
            'people' => User::whereIn('id', $page->pluck('user_id')->filter()->unique())->pluck('name', 'id'),
            'caseFor' => fn (ActivityLog $log) => match (true) {
                $log->subject_type === $caseMorph => 'CASE-'.$log->subject_id,
                $log->subject_type === $incidentMorph && isset($incidentCases[$log->subject_id]) => 'CASE-'.$incidentCases[$log->subject_id],
                is_string($log->properties['case'] ?? null) => $log->properties['case'],
                default => null,
            },
            'clients' => Client::visibleTo($user)->orderBy('name')->get(['id', 'name', 'code']),
            'clientCodes' => Client::pluck('code', 'id'),
            'events' => AuditEvent::caseTrail(),
            'filters' => $filters,
        ]);
    }

    public function export(AuditLogFilterRequest $request): StreamedResponse
    {
        $filters = array_filter($request->validated(), fn ($value) => $value !== null);
        $query = $this->filtered($filters);

        // Freeze the extract: exactly the rows that exist now, so the file matches its log row.
        $lastId = (int) (clone $query)->max('id');
        $rows = (clone $query)->where('id', '<=', $lastId)->count();

        // Taking data out of the SOC is itself a security event: logged before anything leaves.
        $this->logger->log(AuditEvent::AUDIT_EXPORTED, null, ['filters' => $filters, 'row_count' => $rows]);

        $emails = User::pluck('email', 'id');
        $codes = Client::pluck('code', 'id');

        return response()->streamDownload(function () use ($query, $lastId, $emails, $codes) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'occurred_at', 'user_email', 'role', 'client', 'event', 'subject_type', 'subject_id', 'ip_address', 'properties', 'hash'], ',', '"', '');

            foreach ($query->where('id', '<=', $lastId)->lazyById(500) as $log) {
                fputcsv($out, array_map([CsvSafe::class, 'cell'], [
                    $log->id,
                    $log->occurred_at?->format('Y-m-d H:i:s'),
                    $log->user_id ? ($emails[$log->user_id] ?? '') : '',
                    $log->role,
                    $log->client_id ? ($codes[$log->client_id] ?? '') : '',
                    $log->event,
                    $log->subject_type,
                    $log->subject_id,
                    $log->ip_address,
                    $log->getRawOriginal('properties'),
                    $log->hash,
                ]), ',', '"', '');
            }

            fclose($out);
        }, 'activity-log-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filtered(array $f): Builder
    {
        return ActivityLog::query()
            ->when($f['event'] ?? null, fn ($q, $event) => $q->where('event', $event))
            ->when($f['client_id'] ?? null, fn ($q, $id) => $q->where('client_id', $id))
            // A user's history = what they did + what was done to them (e.g. failed logins against them).
            ->when($f['user_id'] ?? null, fn ($q, $id) => $q->where(fn ($q) => $q
                ->where('user_id', $id)
                ->orWhere(fn ($q) => $q->where('subject_type', User::class)->where('subject_id', $id))))
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('occurred_at', '>=', Carbon::parse($d)->startOfDay()))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('occurred_at', '<=', Carbon::parse($d)->endOfDay()));
    }

    /** Names for the User column in one query, for actors and target accounts. */
    private function peopleFor(Collection $logs): Collection
    {
        $ids = $logs->pluck('user_id')
            ->merge($logs->where('subject_type', User::class)->pluck('subject_id'))
            ->filter()
            ->unique();

        return User::whereIn('id', $ids)->get(['id', 'name', 'email'])->keyBy('id');
    }
}
