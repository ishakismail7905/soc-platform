<?php

namespace App\Http\Controllers;

use App\Http\Requests\Portal\StoreCommentRequest;
use App\Models\IncidentCase;
use App\Services\ActivityLogger;
use App\Services\CaseService;
use App\Services\ClientPortal;
use App\Support\AuditEvent;
use App\Support\PortalCase;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The client portal (wireframe 17, FR-14). Views get PortalCase objects only. The landing page is
 * the `dashboard` route, which DashboardController hands over for users with portal.view.
 */
class PortalController extends Controller
{
    public function __construct(private ClientPortal $portal, private ActivityLogger $logger) {}

    public function dashboard(Request $request): View
    {
        $user = $request->user();
        $case = $request->query('case') === null ? null : $this->visibleCase($request, $request->query('case'));

        if ($case !== null) {
            // Logged before anything is shown.
            $this->logger->log(AuditEvent::SENSITIVE_VIEW, $case, ['client_id' => $case->client_id, 'case' => $case->reference()]);
        }

        return view('dashboard.client', [
            'clientName' => $user->clientScopeLabel(),
            'tiles' => $this->portal->tiles($user),
            'cases' => $this->portal->list($user),
            'selected' => $case === null ? null : PortalCase::for($case),
            'comments' => $case === null ? [] : $this->portal->comments($case, $user),
            'reports' => $this->portal->monthlyReports($user, 3),
            'canComment' => $user->can('portal.comment') && Settings::get(Settings::PORTAL_COMMENTS),
        ]);
    }

    /** Monthly Reports: the viewer's own client only. Downloads go through ReportController. */
    public function reports(Request $request): View
    {
        return view('portal.reports', [
            'clientName' => $request->user()->clientScopeLabel(),
            'reports' => $this->portal->monthlyReports($request->user()),
        ]);
    }

    public function comment(StoreCommentRequest $request, CaseService $cases, string $id): RedirectResponse
    {
        $case = $this->visibleCase($request, $id);
        $cases->addClientComment($case, $request->validated()['body'], $request->user());

        return redirect()->route('dashboard', ['case' => $case->id])->with('status', "Comment added to {$case->reference()}.");
    }

    /** Foreign, missing, internal, merged, dismissed and malformed ids are all the same 403. */
    private function visibleCase(Request $request, mixed $id): IncidentCase
    {
        abort_unless(is_string($id) && ctype_digit($id), 403);

        return $this->portal->casesFor($request->user())->find($id) ?? abort(403);
    }
}
