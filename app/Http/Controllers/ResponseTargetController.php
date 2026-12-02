<?php

namespace App\Http\Controllers;

use App\Enums\AlertSeverity;
use App\Enums\TargetUnit;
use App\Http\Requests\Targets\RemoveOverrideRequest;
use App\Http\Requests\Targets\StoreOverrideRequest;
use App\Http\Requests\Targets\UpdateTargetsRequest;
use App\Models\Client;
use App\Models\ResponseTarget;
use App\Services\ResponseTargetService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Response Targets (wireframe 13), FR-9. Super Admin only (targets.manage, checked on the
 * routes). Targets are platform settings, not client data, so there is no client scoping here.
 * Changes apply to new cases only and are logged as TARGETS_UPDATED by the service.
 */
class ResponseTargetController extends Controller
{
    public function __construct(private ResponseTargetService $targets) {}

    public function index(Request $request): View
    {
        $order = array_flip(['critical', 'high', 'medium', 'low']);

        return view('targets.index', [
            'defaults' => ResponseTarget::whereNull('client_id')->get()
                ->sortBy(fn (ResponseTarget $t) => $order[$t->severity->value])->values(),
            'overrides' => ResponseTarget::with('client')->whereNotNull('client_id')->get()
                ->sortBy(fn (ResponseTarget $t) => [$t->client->name, $order[$t->severity->value]])->values(),
            'clients' => Client::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'severities' => [AlertSeverity::Critical, AlertSeverity::High, AlertSeverity::Medium, AlertSeverity::Low],
            'units' => TargetUnit::cases(),
            'nearPercent' => (int) config('soc.targets.near_percent'),
            'adding' => $request->boolean('add'),
        ]);
    }

    public function update(UpdateTargetsRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $changes = $this->targets->updateDefaults($data['targets'], $data['reason'], $request->user());

        return redirect()->route('targets.index')->with('status', $changes === []
            ? 'Nothing changed.'
            : 'Default targets saved. They apply to new cases, and the change is in the activity log.');
    }

    public function storeOverride(StoreOverrideRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $client = Client::findOrFail($data['client_id']);
        $severity = AlertSeverity::from($data['severity']);
        $this->targets->saveOverride($client, $severity, $data, $data['reason'], $request->user());

        return redirect()->route('targets.index')
            ->with('status', "Override saved for {$client->name} ({$severity->label()}). It applies to new cases.");
    }

    public function removeOverride(RemoveOverrideRequest $request, string $id): RedirectResponse
    {
        abort_unless(ctype_digit($id), 403);
        $override = ResponseTarget::with('client')->whereNotNull('client_id')->find($id) ?? abort(404);
        $this->targets->removeOverride($override, $request->validated()['reason'], $request->user());

        return redirect()->route('targets.index')
            ->with('status', "Override removed. {$override->client->name} is back on the default for {$override->severity->label()}.");
    }
}
