@extends('layouts.app')

@section('section', 'Configuration')
@section('title', 'Correlation Rules')

@section('content')
@include('rules.partials.tabs', ['active' => 'rules'])

@if ($errors->toggle->any())
    <div class="alert alert-danger py-2 small" role="alert">
        Turning a rule on or off needs a reason. {{ $errors->toggle->first() }}
    </div>
@endif

<div class="card border-0 shadow-sm mb-3">
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-baseline gap-2 mb-3">
            <h2 class="h6 fw-bold mb-0 me-auto">Rules R1–R4</h2>
            <span class="small text-body-secondary">Thresholds and windows are settings, not hard-coded</span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th scope="col">On</th>
                        <th scope="col">Rule</th>
                        <th scope="col">Condition</th>
                        <th scope="col">Threshold</th>
                        <th scope="col">Window</th>
                        <th scope="col"><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rules as $rule)
                        @php($code = $rule->code->value)
                        <tr>
                            <td>
                                @if ($rule->enabled)
                                    <span class="badge text-bg-success">On</span>
                                @else
                                    <span class="badge text-bg-secondary">Off</span>
                                @endif
                            </td>
                            <td class="text-nowrap">{{ $code }} {{ $rule->code->label() }}</td>
                            <td class="small">{{ $rule->condition() }}</td>
                            <td class="text-nowrap">{{ $rule->thresholdLabel() }}</td>
                            <td class="text-nowrap">{{ $rule->windowLabel() }}</td>
                            <td>
                                <div class="d-flex flex-wrap gap-2 justify-content-end">
                                    <form method="POST" action="{{ route('rules.toggle', $code) }}" class="d-flex gap-1">
                                        @csrf
                                        <input type="hidden" name="enabled" value="{{ $rule->enabled ? 0 : 1 }}">
                                        <label for="toggle-reason-{{ $code }}" class="visually-hidden">Reason for turning {{ $code }} {{ $rule->enabled ? 'off' : 'on' }}</label>
                                        <input id="toggle-reason-{{ $code }}" name="reason" class="form-control form-control-sm" maxlength="500" required placeholder="Reason">
                                        <button type="submit" class="btn btn-sm text-nowrap {{ $rule->enabled ? 'btn-outline-danger' : 'btn-outline-success' }}">
                                            {{ $rule->enabled ? 'Turn off' : 'Turn on' }}
                                        </button>
                                    </form>
                                    <a href="{{ route('rules.index', ['edit' => $code]) }}" class="btn btn-outline-dark btn-sm">Edit<span class="visually-hidden"> {{ $code }}</span></a>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-xl-6">
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body">
                <h2 class="h6 fw-bold mb-3">Fixed system rules (not editable)</h2>
                <dl class="row small mb-0">
                    <dt class="col-sm-4 fw-normal text-body-secondary">Auto-case</dt>
                    <dd class="col-sm-8">Any Critical alert, or malware detected on a server, skips correlation and opens or joins a case immediately</dd>
                    <dt class="col-sm-4 fw-normal text-body-secondary">Severity</dt>
                    <dd class="col-sm-8">Incident severity = highest alert severity in the group</dd>
                    <dt class="col-sm-4 fw-normal text-body-secondary">No duplicates</dt>
                    <dd class="col-sm-8 mb-0">A matching alert attaches to the existing open case</dd>
                </dl>
            </div>
        </div>

        @if ($editing)
            @include('rules.partials.edit', ['rule' => $editing])
        @endif
    </div>

    <div class="col-xl-6">
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <div class="d-flex align-items-center mb-3">
                    <h2 class="h6 fw-bold mb-0 me-auto">Whitelist (preview)</h2>
                    <a href="{{ route('rules.whitelist') }}#add" class="btn btn-outline-dark btn-sm">+ Add IP / CIDR</a>
                </div>
                @include('rules.partials.whitelist-table', ['entries' => $whitelist, 'withRemove' => false])
                @include('rules.partials.whitelist-note')
            </div>
        </div>
    </div>
</div>
@endsection
