<?php

namespace App\Http\Controllers;

use App\Enums\AlertSeverity;
use App\Enums\CaseNoteKind;
use App\Enums\CaseStatus;
use App\Enums\Permission;
use App\Enums\Role;
use App\Http\Requests\CaseFilterRequest;
use App\Http\Requests\Cases\AddCaseNoteRequest;
use App\Http\Requests\Cases\AssignCaseRequest;
use App\Http\Requests\Cases\ClientDataRequest;
use App\Http\Requests\Cases\ClientSummaryRequest;
use App\Http\Requests\Cases\ResolveCaseRequest;
use App\Models\Alert;
use App\Models\Client;
use App\Models\IncidentCase;
use App\Models\User;
use App\Services\CaseService;
use App\Services\ClientPortal;
use App\Support\AuditEvent;
use App\Support\CaseTargetProgress;
use App\Support\CaseTimeline;
use App\Support\EscalationBanner;
use App\Support\PortalCase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Incident Cases (IT Manager) and My Cases (SOC Analyst), wireframe 10. Table 3.2 cases.view.
 * Every query starts from IncidentCase::visibleTo, so an analyst only ever sees their clients (FR-14).
 */
class CaseController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private CaseService $cases) {}

    public function index(CaseFilterRequest $request): View
    {
        $user = $request->user();
        $canAssign = $user->role?->allows(Permission::CasesAssign) ?? false;
        $filters = $request->validated() + [
            'status' => 'active',
            // D-1: analysts start on "Assigned to me"; the rest of their clients' cases are one filter away.
            'assigned' => $canAssign ? 'all' : 'me',
        ];

        $cases = $this->filtered(IncidentCase::visibleTo($user), $filters, $user)
            ->with(['client', 'assignee'])
            ->addSelect(['alerts_count' => Alert::selectRaw('count(*)')
                ->whereColumn('alerts.incident_id', 'cases.incident_id')->where('alerts.status', 'linked')])
            ->mostUrgentFirst()->orderByDesc('opened_at')->orderByDesc('id')
            ->paginate(25)->withQueryString();

        // Eligible assignees per client on this page, from the one rule in CaseService.
        $assignees = $canAssign
            ? $cases->getCollection()->pluck('client_id')->unique()->mapWithKeys(fn (?int $clientId) => [
                (string) $clientId => CaseService::assignable($clientId)->orderBy('name')->get(['id', 'name']),
            ])
            : collect();

        return view('cases.index', [
            'cases' => $cases,
            'filters' => $filters,
            'canAssign' => $canAssign,
            'assignees' => $assignees,
            'heading' => $user->role === Role::SocAnalyst ? 'My Cases' : 'Incident Cases',
            'clients' => Client::visibleTo($user)->orderBy('name')->get(['id', 'name']),
            'people' => $canAssign
                ? User::whereIn('role', [Role::SocAnalyst->value, Role::ItManager->value])->orderBy('name')->get(['id', 'name'])
                : collect(),
            'severities' => AlertSeverity::cases(),
            'statuses' => CaseFilterRequest::statusOptions(),
            'targets' => CaseFilterRequest::TARGETS,
            'now' => now(),
        ]);
    }

    /** FR-8: the IT Manager assigns or reassigns. Scoped lookup first, so a foreign or missing case is the same 403. */
    public function assign(AssignCaseRequest $request, string $id): RedirectResponse
    {
        abort_unless(ctype_digit($id), 403);
        $case = IncidentCase::visibleTo($request->user())->find($id) ?? abort(403);
        $this->authorize('assign', $case);

        $assignee = User::findOrFail($request->validated()['assignee_id']);
        $this->cases->assign($case, $assignee, $request->user());

        return back()->with('status', "{$case->reference()} assigned to {$assignee->name}.");
    }

    /** Case detail, wireframe 11: tabs Timeline, Linked alerts, Evidence and Audit trail. */
    public function show(Request $request, string $id): View
    {
        $case = $this->visibleCase($request, $id);
        $this->authorize('view', $case);
        $case->load(['client', 'incident', 'assignee', 'assignedBy', 'resolvedBy', 'closedBy', 'clientNotifiedBy']);
        $user = $request->user();
        $canAssign = $user->can('assign', $case) && in_array($case->status, [CaseStatus::Open, CaseStatus::InProgress], true);

        $tab = in_array($request->query('tab'), ['alerts', 'evidence', 'audit'], true) ? $request->query('tab') : 'timeline';
        $trail = CaseTimeline::auditTrail($case);
        $alerts = $this->linkedAlerts($case);

        return view('cases.show', [
            'case' => $case,
            'tab' => $tab,
            'alerts' => $alerts,
            'evidence' => $case->evidence()->with('user:id,name')->orderByDesc('id')->get(),
            'lateAlerts' => $case->resolved_at ? $alerts->where('received_at', '>', $case->resolved_at)->count() : 0,
            'newAlerts' => $case->status === CaseStatus::InProgress
                ? (int) IncidentCase::whereKey($case->id)->withNewAlertsCount()->first()->new_alerts_count : 0,
            'timeline' => CaseTimeline::for($case),
            'trail' => $trail,
            'acknowledgedBy' => $trail->last(fn ($log) => $log->event === AuditEvent::CASE_ACKNOWLEDGED)?->user?->name,
            'progress' => CaseTargetProgress::for($case),
            'canWork' => $request->user()->can('work', $case),
            'canPrint' => $request->user()->can('printOwn', $case),
            'isAnalyst' => $user->role === Role::SocAnalyst,
            // IT Manager review (wireframe 12).
            'canClose' => $user->can('close', $case),
            'canChangeSeverity' => $user->can('changeSeverity', $case)
                && in_array($case->status, [CaseStatus::Open, CaseStatus::InProgress, CaseStatus::Resolved], true),
            'canAssign' => $canAssign,
            'assignees' => $canAssign ? CaseService::assignable($case->client_id)->orderBy('name')->get(['id', 'name']) : collect(),
            'severities' => AlertSeverity::cases(),
            // What the client sees of this case (FR-14); null when the portal does not show it.
            'defaultSummary' => ClientPortal::shows($case) ? PortalCase::defaultSummary($case) : null,
            'canEditSummary' => $user->can('editClientSummary', $case),
            'clientComments' => $case->clientComments()->with('user:id,name')->orderBy('id')->get(),
        ]);
    }

    /** "May print their own case" (Table 3.2): a plain page with the print stylesheet. */
    public function print(Request $request, string $id): View
    {
        $case = $this->visibleCase($request, $id);
        $this->authorize('printOwn', $case);
        $case->load(['client', 'incident', 'assignee', 'assignedBy', 'resolvedBy']);

        return view('cases.print', [
            'case' => $case,
            'alerts' => $this->linkedAlerts($case),
            'evidence' => $case->evidence()->with('user:id,name')->orderBy('id')->get(),
            'timeline' => CaseTimeline::for($case)->reverse()->values(),
            'printedBy' => $request->user(),
        ]);
    }

    /** Open → In Progress, by the assignee (Figure 3.27). */
    public function acknowledge(Request $request, string $id): RedirectResponse
    {
        $case = $this->workableCase($request, $id);
        $this->cases->acknowledge($case, $request->user());

        return back()->with('status', "{$case->reference()} acknowledged; it is now In Progress.");
    }

    public function addNote(AddCaseNoteRequest $request, string $id): RedirectResponse
    {
        $case = $this->workableCase($request, $id);
        $data = $request->validated();
        $kind = CaseNoteKind::from($data['kind']);
        $this->cases->addNote($case, $kind, $data['body'], $request->user());

        return back()->with('status', ($kind === CaseNoteKind::Action ? 'Action' : 'Note')." added to {$case->reference()}.");
    }

    public function flagClientData(ClientDataRequest $request, string $id): RedirectResponse
    {
        $case = $this->workableCase($request, $id);
        $involved = $request->validated()['client_data_involved'] === '1';
        $this->cases->flagClientData($case, $involved, $request->user());

        return back()->with('status', 'Client data involved: '.($involved ? 'Yes. The IT Manager decides on client notification.' : 'No.'));
    }

    /** The client-facing wording (D-1), by the assignee or the IT Manager. */
    public function clientSummary(ClientSummaryRequest $request, string $id): RedirectResponse
    {
        $case = $this->visibleCase($request, $id);
        $this->authorize('editClientSummary', $case);
        $this->cases->changeClientSummary($case, $request->validated()['client_summary'], $request->user());

        return back()->with('status', "Client summary of {$case->reference()} saved.");
    }

    /** In Progress → Resolved with root cause, resolution summary and lessons learned. */
    public function resolve(ResolveCaseRequest $request, string $id): RedirectResponse
    {
        $case = $this->workableCase($request, $id);
        $this->cases->resolve($case, $request->validated(), $request->user());

        return back()->with('status', "{$case->reference()} resolved. It now waits for IT Manager review.");
    }

    /** FR-14 pattern: a case of another client and a missing one are the same 403. */
    private function visibleCase(Request $request, string $id): IncidentCase
    {
        abort_unless(ctype_digit($id), 403);

        return IncidentCase::visibleTo($request->user())->find($id) ?? abort(403);
    }

    /** The analyst's own actions: visible, and assigned to them (policy "work", Review Focus 1). */
    private function workableCase(Request $request, string $id): IncidentCase
    {
        $case = $this->visibleCase($request, $id);
        $this->authorize('work', $case);

        return $case;
    }

    private function linkedAlerts(IncidentCase $case): Collection
    {
        return Alert::where('incident_id', $case->incident_id)->where('status', 'linked')
            ->orderBy('detected_at')->orderBy('id')->get();
    }

    private function filtered(Builder $query, array $f, User $user): Builder
    {
        $now = now();
        $running = [CaseStatus::Open->value, CaseStatus::InProgress->value];

        return $query
            ->when($f['status'] === 'active', fn (Builder $q) => $q->whereIn('status', [CaseStatus::Open->value, CaseStatus::InProgress->value, CaseStatus::Resolved->value]))
            ->when(! in_array($f['status'], ['active', 'all'], true), fn (Builder $q) => $q->where('status', $f['status']))
            ->when($f['severity'] ?? null, fn (Builder $q, $s) => $q->where('severity', $s))
            ->when($f['client_id'] ?? null, fn (Builder $q, $id) => $q->where('client_id', $id))
            ->tap(fn (Builder $q) => match ($f['assigned']) {
                'all' => $q,
                'me' => $q->where('assigned_to', $user->id),
                'unassigned' => $q->whereNull('assigned_to'),
                default => $q->where('assigned_to', (int) $f['assigned']),
            })
            // Breached is worked out from the due times as well as the monitor's flags, so it is never
            // a minute behind; "near" needs the 75% calculation and so comes from the monitor's flags.
            ->when(($f['target'] ?? null) === 'breached', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('ack_flag', 'breached')->orWhere('resolve_flag', 'breached')
                ->orWhere(fn (Builder $q) => $q->where('status', CaseStatus::Open->value)->whereNull('acknowledged_at')->where('ack_due_at', '<=', $now))
                ->orWhere(fn (Builder $q) => $q->whereIn('status', $running)->where('resolve_due_at', '<=', $now))))
            // The same cases the dashboard list and the banner count.
            ->when(($f['target'] ?? null) === 'attention', fn (Builder $q) => EscalationBanner::needingAttention($q))
            ->when(($f['target'] ?? null) === 'near', fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('ack_flag', 'near')->orWhere('resolve_flag', 'near')))
            ->when($f['q'] ?? null, fn (Builder $q, string $term) => $this->search($q, trim($term)));
    }

    /** One box for a case ID (CASE-123) or words from the title. */
    private function search(Builder $query, string $term): Builder
    {
        if (preg_match('/^CASE-(\d{1,18})$/i', $term, $m)) {
            return $query->whereKey((int) $m[1]);
        }

        // Wildcards typed by the user are matched literally.
        return $query->where('title', 'like', '%'.addcslashes($term, '\\%_').'%');
    }
}
