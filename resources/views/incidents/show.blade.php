@extends('layouts.app')

@section('section', 'Monitoring / Incidents')
@section('title', $incident->reference().' · Merge or Split')

@section('content')
@php($canChange = auth()->user()->can('alerts.triage') && $incident->status === \App\Enums\IncidentStatus::Open)
@php($case = $incident->incidentCase)

<div class="alert alert-light border border-dark-subtle small py-2" role="note">
    Use this when the correlation rules grouped alerts wrongly. Moving alerts recalculates incident severity as the highest remaining alert and is written to the audit trail.
</div>

@if ($errors->any())
    <div class="alert alert-danger py-2 small" role="alert">{{ $errors->first() }}</div>
@endif

{{-- One POST form; the checkboxes, reason and buttons join it through the form attribute, so the target picker (a GET form) can sit between them without nesting forms. --}}
@if ($canChange)
    <form id="incident-change" method="POST" action="{{ route('incidents.split', $incident->id) }}">
        @csrf
        @if ($target)
            <input type="hidden" name="target_id" value="{{ $target->id }}">
        @endif
    </form>
@endif

<div class="row g-3">
    <div class="col-xl-8">
        <div class="card">
            <div class="card-body">
                <div class="d-flex align-items-start gap-2 mb-2">
                    <h2 class="card-title mb-0 me-auto">
                        {{ $incident->reference() }} · {{ $incident->title }} (rule {{ $incident->rule->value }}) · {{ $incident->client?->name ?? 'Internal' }}
                    </h2>
                    <span class="badge {{ $incident->severity->badgeClass() }}">{{ $incident->severity->label() }}</span>
                </div>
                <p class="small text-body-secondary mb-3">
                    @if ($case && auth()->user()->can('cases.view'))
                        <a href="{{ route('cases.show', $case->id) }}">{{ $case->reference() }}</a>
                    @else
                        {{ $case?->reference() ?? 'No case' }}
                    @endif
                    · Status: {{ $incident->status->label() }}
                    @if ($incident->mergedInto)
                        · Merged into <a href="{{ route('incidents.show', $incident->mergedInto->id) }}">{{ $incident->mergedInto->reference() }}</a>
                    @endif
                </p>

                @if ($alerts->isEmpty())
                    <p class="small mb-0">No alerts are linked to this incident any more.</p>
                @else
                    <div class="table-responsive">
                        <table aria-label="Alerts in this incident" class="table table-sm align-middle small mb-3">
                            <thead class="table-light">
                                <tr>
                                    @if ($canChange)<th scope="col"><span class="visually-hidden">Select</span></th>@endif
                                    <th scope="col">Alert</th>
                                    <th scope="col">Time (MYT)</th>
                                    <th scope="col">Asset</th>
                                    <th scope="col">Event</th>
                                    <th scope="col">Severity</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($alerts as $alert)
                                    <tr>
                                        @if ($canChange)
                                            <td>
                                                <input class="form-check-input" type="checkbox" form="incident-change" name="alerts[]" value="{{ $alert->id }}"
                                                       id="alert-{{ $alert->id }}" @checked(in_array((string) $alert->id, array_map('strval', (array) old('alerts', [])), true))>
                                                <label class="visually-hidden" for="alert-{{ $alert->id }}">Select {{ $alert->reference() }}</label>
                                            </td>
                                        @endif
                                        <td><a href="{{ route('alerts.show', $alert->id) }}">{{ $alert->reference() }}</a></td>
                                        <td class="text-nowrap">{{ $alert->detected_at->format('d M H:i') }}</td>
                                        <td>{{ $alert->asset }}</td>
                                        <td>{{ $alert->event_type->label() }}</td>
                                        <td><span class="badge {{ $alert->severity->badgeClass() }}">{{ $alert->severity->label() }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                @if ($canChange)
                    <div class="d-flex flex-wrap gap-2">
                        <button type="submit" form="incident-change" formaction="{{ route('incidents.split', $incident->id) }}" class="btn btn-dark btn-sm">Split selected into new incident</button>
                        @if ($target)
                            <button type="submit" form="incident-change" formaction="{{ route('incidents.move', $incident->id) }}" class="btn btn-outline-dark btn-sm">Move selected to {{ $target->reference() }}</button>
                            <button type="submit" form="incident-change" formaction="{{ route('incidents.merge', $incident->id) }}" class="btn btn-outline-dark btn-sm">Merge whole group into {{ $target->reference() }}</button>
                        @else
                            <button type="button" class="btn btn-outline-secondary btn-sm" disabled>Move selected to… (choose a target)</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" disabled>Merge whole group into… (choose a target)</button>
                        @endif
                    </div>
                @endif
            </div>
        </div>
    </div>

    @if ($canChange)
        <div class="col-xl-4">
            <div class="card">
                <div class="card-body">
                    <h2 class="card-title mb-3">Merge into another open incident</h2>

                    <form method="GET" action="{{ route('incidents.show', $incident->id) }}" class="mb-3">
                        <label for="target" class="form-label small fw-semibold">Target incident</label>
                        <div class="d-flex gap-2">
                            <select id="target" name="target" class="form-select form-select-sm">
                                <option value="">Choose an incident</option>
                                @foreach ($targets as $option)
                                    <option value="{{ $option->id }}" @selected($target?->id === $option->id)>
                                        {{ $option->reference() }} · {{ $option->incidentCase?->reference() ?? 'no case' }} · {{ $option->title }} ({{ $option->rule->value }})
                                    </option>
                                @endforeach
                            </select>
                            <button type="submit" class="btn btn-outline-dark btn-sm">Preview</button>
                        </div>
                        @if ($targets->isEmpty())
                            <p class="small text-body-secondary mt-1 mb-0">No other open incident for this client.</p>
                        @endif
                    </form>

                    <dl class="small mb-3">
                        <div class="row py-2 border-bottom">
                            <dt class="col-5 fw-normal text-body-secondary">Resulting severity</dt>
                            <dd class="col-7 mb-0">
                                @if ($target)
                                    Merge: {{ ucfirst($mergedSeverity->value) }} (highest alert across both groups).
                                    Move: {{ $target->reference() }} becomes the highest of its alerts and the moved ones; {{ $incident->reference() }} keeps its highest remaining alert.
                                @else
                                    Choose a target to see the effect. A split takes the highest of the selected alerts.
                                @endif
                            </dd>
                        </div>
                        <div class="row py-2 border-bottom">
                            <dt class="col-5 fw-normal text-body-secondary">Case effect</dt>
                            <dd class="col-7 mb-0">
                                @if ($target)
                                    Alerts attach to {{ $target->incidentCase?->reference() ?? 'its case' }}; no duplicate case. After a merge, {{ $case?->reference() ?? 'this case' }} is marked merged.
                                @else
                                    A split opens a new incident with its own case.
                                @endif
                            </dd>
                        </div>
                    </dl>

                    <label for="reason" class="form-label small fw-semibold">Reason (required, audited)</label>
                    <input id="reason" name="reason" form="incident-change" value="{{ old('reason') }}"
                           class="form-control form-control-sm mb-3 @error('reason') is-invalid @enderror"
                           required minlength="5" maxlength="500" placeholder="e.g. same attacker campaign across web tier" @if ($errors->has('reason')) aria-describedby="reason-error" @endif>
                    <x-field-error name="reason" />

                    <a href="{{ route('incidents.show', $incident->id) }}" class="btn btn-outline-dark btn-sm">Cancel</a>
                    <p class="small text-body-secondary mt-2 mb-0">Use the buttons under the alert list to split, move or merge. Every action is written to the audit trail.</p>
                </div>
            </div>
        </div>
    @endif
</div>
@endsection
