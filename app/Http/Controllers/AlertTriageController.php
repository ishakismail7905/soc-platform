<?php

namespace App\Http\Controllers;

use App\Http\Requests\Alerts\FalsePositiveRequest;
use App\Models\Alert;
use App\Services\TriageService;
use Illuminate\Http\RedirectResponse;

/**
 * Analyst actions on wireframe 06 (FR-6). alerts.triage on the route: Super Admin, IT Manager, SOC Analyst.
 */
class AlertTriageController extends Controller
{
    public function __construct(private TriageService $triage) {}

    public function falsePositive(FalsePositiveRequest $request, string $id): RedirectResponse
    {
        // Same 403 for another client's alert and a missing one (FR-14).
        abort_unless(ctype_digit($id), 403);
        $alert = Alert::visibleTo($request->user())->find($id) ?? abort(403);

        $result = $this->triage->markFalsePositive($alert, $request->validated()['reason'], $request->user());

        $incident = $result['incident'];
        $message = "{$alert->reference()} marked as a false positive.";
        if ($incident !== null && $result['dismissed']) {
            $message .= " {$incident->reference()} and its case were dismissed: no alerts are left in it.";
        } elseif ($incident !== null) {
            $message .= " It left {$incident->reference()}, whose severity is now {$incident->severity->label()}.";
        }

        return redirect()->route('alerts.show', $alert->id)->with('status', $message);
    }
}
