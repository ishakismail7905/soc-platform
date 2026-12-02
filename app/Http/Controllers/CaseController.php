<?php

namespace App\Http\Controllers;

use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\Permission;
use App\Enums\Role;
use App\Http\Requests\CaseFilterRequest;
use App\Http\Requests\Cases\AssignCaseRequest;
use App\Models\Alert;
use App\Models\Client;
use App\Models\IncidentCase;
use App\Models\User;
use App\Services\CaseService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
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
            ->orderByDesc('opened_at')->orderByDesc('id')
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
            ->when(in_array($f['target'] ?? null, ['breached', 'attention'], true) ? $f['target'] : null, fn (Builder $q, $target) => $q->where(fn (Builder $q) => $q
                ->where('ack_flag', 'breached')->orWhere('resolve_flag', 'breached')
                ->orWhere(fn (Builder $q) => $q->where('status', CaseStatus::Open->value)->whereNull('acknowledged_at')->where('ack_due_at', '<=', $now))
                ->orWhere(fn (Builder $q) => $q->whereIn('status', $running)->where('resolve_due_at', '<=', $now))
                ->when($target === 'attention', fn (Builder $q) => $q->orWhere('ack_flag', 'near')->orWhere('resolve_flag', 'near'))))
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
