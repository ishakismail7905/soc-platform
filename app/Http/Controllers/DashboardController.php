<?php

namespace App\Http\Controllers;

use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Models\Client;
use App\Models\User;
use App\Services\DashboardMetrics;
use App\Support\ClientFilter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The role-specific landing page (FR-15): IT Manager and Super Admin get the SOC dashboard
 * (wireframe 03), analysts get My Workspace (wireframe 04), Client Viewers the portal, the Auditor
 * the activity log. Every number comes from DashboardMetrics, which only sees the user's clients.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if ($user->can('dashboard.internal')) {
            return $user->role === Role::SocAnalyst ? $this->workspace($user) : $this->internal($request, $user);
        }

        if ($user->can('portal.view')) {
            return app(PortalController::class)->dashboard($request);
        }

        if ($user->role === Role::Auditor) {
            return redirect()->route('audit.index'); // the Auditor's home is the activity log
        }

        abort(403); // no role, no dashboard (fail closed)
    }

    private function internal(Request $request, User $user): View
    {
        $clientId = ClientFilter::currentId($user);
        $metrics = new DashboardMetrics($user, $clientId);
        $range = $request->query('range') === '24h' ? '24h' : '7d';
        $bySeverity = $metrics->openCasesBySeverity();

        return view('dashboard.internal', [
            'filterClient' => $clientId !== null ? Client::find($clientId, ['id', 'name']) : null,
            'bySeverity' => $bySeverity,
            'targets' => $metrics->targetCounts(),
            'alerts24h' => $metrics->alertsLast24h(),
            'times' => $metrics->responseTimes(),
            'range' => $range,
            'volume' => $metrics->alertVolume($range),
            'severityChart' => [
                'labels' => ['Critical', 'High', 'Medium', 'Low'],
                'values' => [$bySeverity['critical'], $bySeverity['high'], $bySeverity['medium'], $bySeverity['low']],
            ],
            'attention' => $metrics->casesNeedingAttention(),
            'workload' => $metrics->analystWorkload(),
            'topIps' => $metrics->topSourceIps(),
            'topEvents' => $metrics->topEventTypes(),
            'topClients' => $clientId === null ? $metrics->topClients() : [],
            'topAssets' => $metrics->topAssets(),
            'now' => now(),
        ]);
    }

    private function workspace(User $user): View
    {
        $metrics = new DashboardMetrics($user);
        $cases = $metrics->myActiveCases();

        return view('dashboard.workspace', [
            'counts' => $metrics->workspaceCounts(),
            'cases' => $cases,
            'firstWaiting' => $cases->first(fn ($case) => $case->status === CaseStatus::Open && $case->acknowledged_at === null),
            'triage' => $metrics->triageQueue()->orderByDesc('alerts.received_at')->orderByDesc('alerts.id')->limit(10)->get(),
            'now' => now(),
        ]);
    }
}
