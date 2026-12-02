@extends('layouts.app')

@section('section', 'Monitoring')
@section('title', 'Alert Queue')

@section('content')
@php($query = request()->except(['tab', 'page']))
<ul class="nav nav-tabs mb-3">
    <li class="nav-item">
        <a class="nav-link {{ $tab === 'all' ? 'active fw-semibold' : '' }}" @if ($tab === 'all') aria-current="page" @endif
           href="{{ route('alerts.index', $query) }}">All alerts ({{ number_format($counts['all']) }})</a>
    </li>
    <li class="nav-item">
        <a class="nav-link {{ $tab === 'new' ? 'active fw-semibold' : '' }}" @if ($tab === 'new') aria-current="page" @endif
           href="{{ route('alerts.index', $query + ['tab' => 'new']) }}">Triage queue · New ({{ number_format($counts['new']) }})</a>
    </li>
    <li class="nav-item">
        <span class="nav-link disabled" aria-disabled="true" title="Arrives with the whitelist in Sprint 3">Suppressed</span>
    </li>
    <li class="nav-item">
        <span class="nav-link disabled" aria-disabled="true" title="Arrives with analyst triage in Sprint 3">False positives</span>
    </li>
</ul>

@if ($errors->any())
    <div class="alert alert-danger py-2 small" role="alert">{{ $errors->first() }}</div>
@endif

<form method="GET" action="{{ route('alerts.index') }}" class="card border-0 shadow-sm mb-3">
    <div class="card-body row g-2 align-items-end">
        <input type="hidden" name="tab" value="{{ $tab }}">
        <div class="col-lg-3">
            <label for="q" class="form-label small fw-semibold">Search</label>
            <input id="q" name="q" value="{{ $filters['q'] ?? '' }}" class="form-control form-control-sm" maxlength="100" placeholder="Search IP, host, alert ID…">
        </div>
        <div class="col-6 col-lg">
            <label for="client_id" class="form-label small fw-semibold">Client</label>
            <select id="client_id" name="client_id" class="form-select form-select-sm">
                <option value="">All</option>
                @foreach ($clients as $c)
                    <option value="{{ $c->id }}" @selected((string) ($filters['client_id'] ?? '') === (string) $c->id)>{{ $c->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-6 col-lg">
            <label for="severity" class="form-label small fw-semibold">Severity</label>
            <select id="severity" name="severity" class="form-select form-select-sm">
                <option value="">All</option>
                @foreach ($severities as $s)
                    <option value="{{ $s->value }}" @selected(($filters['severity'] ?? '') === $s->value)>{{ ucfirst($s->value) }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-6 col-lg">
            <label for="status" class="form-label small fw-semibold">Status</label>
            <select id="status" name="status" class="form-select form-select-sm">
                <option value="">All</option>
                @foreach (['new' => 'New', 'suppressed' => 'Suppressed', 'false_positive' => 'False Positive', 'linked' => 'Linked to Case'] as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-6 col-lg">
            <label for="source_tool" class="form-label small fw-semibold">Source tool</label>
            <select id="source_tool" name="source_tool" class="form-select form-select-sm">
                <option value="">All</option>
                @foreach ($tools as $tool)
                    <option value="{{ $tool }}" @selected(($filters['source_tool'] ?? '') === $tool)>{{ $tool }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-6 col-lg">
            <label for="period" class="form-label small fw-semibold">Received</label>
            <select id="period" name="period" class="form-select form-select-sm">
                @foreach ($periods as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['period'] ?? '24h') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-12 d-flex gap-2">
            <button type="submit" class="btn btn-outline-dark btn-sm">Filter</button>
            <a href="{{ route('alerts.index') }}" class="btn btn-outline-secondary btn-sm">Clear</a>
            @can('alerts.upload')
                <a href="{{ route('alerts.upload.create') }}" class="btn btn-dark btn-sm ms-auto">Upload CSV / JSON</a>
            @endcan
        </div>
    </div>
</form>

<div class="card border-0 shadow-sm">
    <div class="card-body">
        <div class="d-flex small text-body-secondary mb-2">
            <span class="me-auto">Marking false positives and merging arrive with triage in Sprint 3 (screens 06 and 07).</span>
            <span>page {{ $alerts->currentPage() }} of {{ max(1, $alerts->lastPage()) }}</span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-2">
                <thead class="table-light">
                    <tr>
                        <th scope="col">Alert ID</th>
                        <th scope="col">Received (MYT)</th>
                        <th scope="col">Source tool</th>
                        <th scope="col">Client · Asset</th>
                        <th scope="col">Event type</th>
                        <th scope="col">Src → Dst</th>
                        <th scope="col">Severity</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($alerts as $a)
                        <tr>
                            <td class="font-monospace small"><a href="{{ route('alerts.show', $a->id) }}">{{ $a->reference() }}</a></td>
                            <td class="small text-nowrap">{{ $a->received_at->format('d M H:i:s') }}</td>
                            <td class="small">{{ $a->source_tool }}</td>
                            <td class="small">{{ $a->client?->name ?? 'Internal' }} · {{ $a->asset }}</td>
                            <td class="small">{{ $a->event_type->label() }}</td>
                            <td class="small font-monospace text-nowrap">@include('alerts.partials.flow', ['alert' => $a])</td>
                            <td><span class="badge {{ $a->severity->badgeClass() }}">{{ $a->severity->label() }}</span></td>
                            <td>@include('alerts.partials.status', ['status' => $a->status])</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="small text-body-secondary">No alerts match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $alerts->links() }}
    </div>
</div>
@endsection
