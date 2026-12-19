<?php

namespace App\Http\Controllers;

use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Http\Requests\Cases\ChangeSeverityRequest;
use App\Http\Requests\Cases\ClientNotifiedRequest;
use App\Http\Requests\Cases\ReturnCaseRequest;
use App\Models\IncidentCase;
use App\Services\CaseService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * IT Manager review of a case (wireframe 12, Table 3.2): close or return a resolved case, change
 * severity, record the client notification and reopen. Each action: scoped lookup (a foreign or
 * missing case is the same 403), the case policy, then CaseService, which checks again under lock.
 */
class CaseReviewController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private CaseService $cases) {}

    /** "Yes, close case": Resolved → Closed. */
    public function close(Request $request, string $id): RedirectResponse
    {
        $case = $this->reviewable($request, $id, 'close');
        $this->cases->close($case, $request->user());

        return back()->with('status', "{$case->reference()} closed.");
    }

    /** "No, return to analyst": Resolved → In Progress with a comment. */
    public function returnToAnalyst(ReturnCaseRequest $request, string $id): RedirectResponse
    {
        $case = $this->reviewable($request, $id, 'close');
        $this->cases->returnToAnalyst($case, $request->validated()['comment'], $request->user());

        return back()->with('status', "{$case->reference()} returned to the analyst; it is In Progress again.");
    }

    public function changeSeverity(ChangeSeverityRequest $request, string $id): RedirectResponse
    {
        $case = $this->reviewable($request, $id, 'changeSeverity');
        $data = $request->validated();
        $severity = AlertSeverity::from($data['severity']);
        $this->cases->changeSeverity($case, $severity, $data['reason'], $request->user());

        $running = in_array($case->fresh()->status, [CaseStatus::Open, CaseStatus::InProgress], true);

        return back()->with('status', "{$case->reference()} severity set to {$severity->label()}".($running ? '; response targets recalculated.' : '.'));
    }

    public function clientNotified(ClientNotifiedRequest $request, string $id): RedirectResponse
    {
        $case = $this->reviewable($request, $id, 'close');
        $at = Carbon::createFromFormat('Y-m-d\TH:i', $request->validated()['notified_at'], config('app.timezone'));
        $this->cases->recordClientNotified($case, $at, $request->user());

        return back()->with('status', "Client notification recorded for {$case->reference()}.");
    }

    /** Closed → Open (D-5). */
    public function reopen(Request $request, string $id): RedirectResponse
    {
        $case = $this->reviewable($request, $id, 'close');
        $this->cases->reopen($case, $request->user());

        return back()->with('status', "{$case->reference()} reopened; it is back in assignment with fresh response targets.");
    }

    private function reviewable(Request $request, string $id, string $ability): IncidentCase
    {
        abort_unless(ctype_digit($id), 403);
        $case = IncidentCase::visibleTo($request->user())->find($id) ?? abort(403);
        $this->authorize($ability, $case);

        return $case;
    }
}
