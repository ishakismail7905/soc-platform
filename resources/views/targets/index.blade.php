@extends('layouts.app')

@section('section', 'Administration')
@section('title', 'Response Targets')

@section('content')
@if (session('status'))
    <div class="alert alert-success py-2 small" role="status">{{ session('status') }}</div>
@endif

@if ($errors->any())
    <div class="alert alert-danger py-2 small" role="alert">
        Nothing was saved.
        <ul class="mb-0 ps-3">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

<form method="POST" action="{{ route('targets.update') }}" novalidate>
    @csrf
    @method('PUT')
    <div class="card mb-3">
        <div class="card-body">
            <div class="d-flex flex-wrap align-items-baseline gap-2 mb-3">
                <h2 class="card-title mb-0 me-auto">Default targets by severity</h2>
                <span class="small text-body-secondary">Working days = Monday to Friday</span>
            </div>
            <div class="table-responsive">
                <table aria-label="Default targets by severity" class="table table-sm align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th scope="col">Severity</th>
                            <th scope="col">Acknowledge within</th>
                            <th scope="col">Resolve within</th>
                            <th scope="col">Escalation when near or breached</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($defaults as $t)
                            @php($sev = $t->severity->value)
                            <tr>
                                <td><span class="badge {{ $t->severity->badgeClass() }}">{{ $t->severity->label() }}</span></td>
                                @foreach (['ack' => 'Acknowledge within', 'resolve' => 'Resolve within'] as $field => $label)
                                    <td>
                                        @include('targets.partials.pair', [
                                            'names' => ["targets[{$sev}][{$field}_value]", "targets[{$sev}][{$field}_unit]"],
                                            'id' => "{$sev}-{$field}",
                                            'errorKey' => "targets.{$sev}.{$field}",
                                            'label' => "{$label}, {$t->severity->label()}",
                                            'value' => old("targets.{$sev}.{$field}_value", $t->{$field.'_value'}),
                                            'selected' => old("targets.{$sev}.{$field}_unit", $t->{$field.'_unit'}->value),
                                        ])
                                    </td>
                                @endforeach
                                <td class="small">
                                    @if ($t->severity === \App\Enums\AlertSeverity::Critical)
                                        Highlight on dashboard; escalate to IT Manager, marked "Escalate to CEO"
                                    @else
                                        Highlight; escalate to IT Manager
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <label for="reason" class="visually-hidden">Reason for changing the default targets</label>
        <input id="reason" name="reason" value="{{ old('targets') ? old('reason') : '' }}" maxlength="500" required
               class="form-control form-control-sm w-auto flex-grow-1 {{ array_key_exists('targets', old()) && $errors->has('reason') ? 'is-invalid' : '' }}"
               placeholder="Reason for the change (required, audited)" @if (array_key_exists('targets', old()) && $errors->has('reason')) aria-describedby="reason-error" @endif>
        <x-field-error name="reason" :when="array_key_exists('targets', old())" />
        <button type="submit" class="btn btn-dark btn-sm">Save targets</button>
        <span class="small text-body-secondary">Changes apply to new cases and are written to the audit log.</span>
    </div>
</form>

<div class="row g-3 mb-3">
    <div class="col-xl-6">
        <div class="card h-100">
            <div class="card-body">
                <h2 class="card-title mb-3">Response-target monitor</h2>
                <div class="row g-3">
                    <div class="col-sm-6">
                        <label for="near_percent" class="form-label small fw-semibold">"Nearly used up" threshold</label>
                        <input id="near_percent" class="form-control" value="{{ $nearPercent }}% of target" readonly disabled>
                    </div>
                    <div class="col-sm-6">
                        <label for="check_schedule" class="form-label small fw-semibold">Check schedule</label>
                        <input id="check_schedule" class="form-control" value="Every 1 minute" readonly disabled>
                    </div>
                </div>
                <p class="small text-body-secondary mt-2 mb-0">
                    Runs in parallel with case handling. Stops when a case is Resolved or Closed.
                    These two values are fixed in this phase.
                </p>
            </div>
        </div>
    </div>

    <div class="col-xl-6">
        <div class="card h-100" id="overrides">
            <div class="card-body">
                <div class="d-flex align-items-center mb-3">
                    <h2 class="card-title mb-0 me-auto">Per-client overrides ({{ $overrides->count() }})</h2>
                    <a href="{{ route('targets.index', ['add' => 1]) }}#add-override" class="btn btn-outline-dark btn-sm">+ Add override</a>
                </div>
                <div class="table-responsive">
                    <table aria-label="Per-client overrides" class="table table-sm align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th scope="col">Client</th>
                                <th scope="col">Severity</th>
                                <th scope="col">Acknowledge</th>
                                <th scope="col">Resolve</th>
                                <th scope="col">Reason</th>
                                <th scope="col"><span class="visually-hidden">Remove</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($overrides as $o)
                                <tr>
                                    <td>{{ $o->client->name }}</td>
                                    <td><span class="badge {{ $o->severity->badgeClass() }}">{{ $o->severity->label() }}</span></td>
                                    <td class="text-nowrap">{{ $o->ack_unit->format($o->ack_value) }}</td>
                                    <td class="text-nowrap">{{ $o->resolve_unit->format($o->resolve_value) }}</td>
                                    <td class="small">{{ $o->reason }}</td>
                                    <td>
                                        <form method="POST" action="{{ route('targets.overrides.remove', $o->id) }}" class="d-flex gap-1 justify-content-end">
                                            @csrf
                                            <label for="remove-reason-{{ $o->id }}" class="visually-hidden">Reason for removing the {{ $o->client->name }} {{ $o->severity->label() }} override</label>
                                            <input id="remove-reason-{{ $o->id }}" name="reason" class="form-control form-control-sm" maxlength="500" required placeholder="Reason">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-body-secondary small">No overrides. Every client uses the default targets.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

@if ($adding || old('client_id'))
    <div class="card mb-3" id="add-override">
        <div class="card-body">
            <h2 class="card-title mb-3">Add override</h2>
            <p class="small text-body-secondary">If the client already has an override for that severity, this replaces it.</p>
            <form method="POST" action="{{ route('targets.overrides.store') }}" novalidate>
                @csrf
                <div class="row g-3 mb-3">
                    <div class="col-md-3">
                        <label for="client_id" class="form-label small fw-semibold">Client</label>
                        <select id="client_id" name="client_id" class="form-select @error('client_id') is-invalid @enderror" required @if ($errors->has('client_id')) aria-describedby="client_id-error" @endif>
                            <option value="">Choose a client</option>
                            @foreach ($clients as $c)
                                <option value="{{ $c->id }}" @selected((string) old('client_id') === (string) $c->id)>{{ $c->name }}</option>
                            @endforeach
                        </select>
                        <x-field-error name="client_id" />
                    </div>
                    <div class="col-md-2">
                        <label for="severity" class="form-label small fw-semibold">Severity</label>
                        <select id="severity" name="severity" class="form-select @error('severity') is-invalid @enderror" required @if ($errors->has('severity')) aria-describedby="severity-error" @endif>
                            @foreach ($severities as $s)
                                <option value="{{ $s->value }}" @selected(old('severity') === $s->value)>{{ $s->label() }}</option>
                            @endforeach
                        </select>
                        <x-field-error name="severity" />
                    </div>
                    @foreach (['ack' => 'Acknowledge within', 'resolve' => 'Resolve within'] as $field => $label)
                        <div class="col-md-3">
                            <span class="form-label small fw-semibold d-block mb-2">{{ $label }}</span>
                            @include('targets.partials.pair', [
                                'names' => ["{$field}_value", "{$field}_unit"],
                                'id' => "override-{$field}",
                                'errorKey' => $field,
                                'label' => $label,
                                'value' => old("{$field}_value"),
                                'selected' => old("{$field}_unit", 'hours'),
                            ])
                        </div>
                    @endforeach
                </div>
                <div class="mb-3">
                    <label for="override-reason" class="form-label small fw-semibold">Reason (required, audited)</label>
                    <input id="override-reason" name="reason" value="{{ array_key_exists('client_id', old()) ? old('reason') : '' }}" maxlength="500" required
                           class="form-control {{ array_key_exists('client_id', old()) && $errors->has('reason') ? 'is-invalid' : '' }}" placeholder="e.g. contract clause 7.2" @if (array_key_exists('client_id', old()) && $errors->has('reason')) aria-describedby="override-reason-error" @endif>
                    <x-field-error name="reason" id="override-reason" :when="array_key_exists('client_id', old())" />
                </div>
                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-dark">Save override</button>
                    <a href="{{ route('targets.index') }}" class="btn btn-outline-secondary">Cancel</a>
                </div>
            </form>
        </div>
    </div>
@endif

<div class="alert alert-light border border-dark-subtle small mb-0" role="note">
    Escalation is shown inside the system (dashboard highlight and banner). Email and Telegram notifications are excluded from this phase.
</div>
@endsection
