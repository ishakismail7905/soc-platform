<?php

namespace App\Http\Controllers;

use App\Enums\IncidentStatus;
use App\Http\Requests\Incidents\IncidentChangeRequest;
use App\Models\Incident;
use App\Models\User;
use App\Services\IncidentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Merge or Split (wireframe 07, FR-6). Every incident is found through Incident::visibleTo, and a
 * target must also be another OPEN incident of the same client, so another client's incident, a merged
 * or dismissed one and a missing id all give the same 403 (FR-14).
 */
class IncidentController extends Controller
{
    public function __construct(private IncidentService $incidents) {}

    public function show(Request $request, string $id): View
    {
        $incident = $this->find($request->user(), $id);
        $incident->load(['client', 'incidentCase', 'mergedInto']);

        $targets = $incident->status === IncidentStatus::Open ? $this->targets($request->user(), $incident)->get() : new Collection;
        $chosen = $request->query('target');
        $target = is_string($chosen) && ctype_digit($chosen) ? $targets->firstWhere('id', (int) $chosen) : null;

        return view('incidents.show', [
            'incident' => $incident,
            'alerts' => $incident->alerts()->where('status', 'linked')->orderBy('detected_at')->orderBy('id')->get(),
            'targets' => $targets,
            'target' => $target,
            // Merged severity = the highest alert across both groups (R2 floor included, as each side already has it).
            'mergedSeverity' => $target ? $this->incidents->highest([$incident->severity, $target->severity]) : null,
        ]);
    }

    public function split(IncidentChangeRequest $request, string $id): RedirectResponse
    {
        $source = $this->find($request->user(), $id);
        $data = $request->validated();

        $new = $this->incidents->split($source, $data['alerts'], $data['reason'], $request->user());

        return redirect()->route('incidents.show', $new->id)->with('status',
            count($data['alerts'])." alert(s) split from {$source->reference()} into {$new->reference()} with {$new->incidentCase->reference()}.");
    }

    public function move(IncidentChangeRequest $request, string $id): RedirectResponse
    {
        $source = $this->find($request->user(), $id);
        $target = $this->findTarget($request, $source);
        $data = $request->validated();

        $emptied = $this->incidents->move($source, $target, $data['alerts'], $data['reason'], $request->user());

        $message = count($data['alerts'])." alert(s) moved from {$source->reference()} to {$target->reference()}.";
        if ($emptied) {
            return redirect()->route('incidents.show', $target->id)
                ->with('status', $message." No alerts were left, so {$source->reference()} and its case are marked merged.");
        }

        return redirect()->route('incidents.show', $source->id)->with('status', $message);
    }

    public function merge(IncidentChangeRequest $request, string $id): RedirectResponse
    {
        $source = $this->find($request->user(), $id);
        $target = $this->findTarget($request, $source);

        $this->incidents->merge($source, $target, $request->validated()['reason'], $request->user());

        return redirect()->route('incidents.show', $target->id)
            ->with('status', "{$source->reference()} merged into {$target->reference()}; its alerts now sit under {$target->fresh('incidentCase')->incidentCase?->reference()}.");
    }

    private function find(User $user, string $id): Incident
    {
        abort_unless(ctype_digit($id), 403);

        return Incident::visibleTo($user)->find($id) ?? abort(403);
    }

    private function findTarget(IncidentChangeRequest $request, Incident $source): Incident
    {
        $id = (string) $request->validated()['target_id'];
        abort_unless(ctype_digit($id), 403);

        return $this->targets($request->user(), $source)->find($id) ?? abort(403);
    }

    /** Open incidents of the same client (or the platform's own, client null), other than this one. */
    private function targets(User $user, Incident $source): Builder
    {
        return Incident::visibleTo($user)
            ->when($source->client_id === null,
                fn (Builder $q) => $q->whereNull('client_id'),
                fn (Builder $q) => $q->where('client_id', $source->client_id))
            ->where('status', IncidentStatus::Open->value)
            ->whereKeyNot($source->id)
            ->with('incidentCase')
            ->orderByDesc('last_seen_at')->orderByDesc('id');
    }
}
