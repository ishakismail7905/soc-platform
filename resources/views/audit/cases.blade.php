@extends('layouts.app')

@section('section', 'Audit')
@section('title', 'Case audit trail')

@section('content')
@include('audit.partials.tabs')

@if ($errors->any())
    <div class="alert alert-danger py-2 small" role="alert">{{ $errors->first() }}</div>
@endif

<form method="GET" action="{{ route('audit.cases') }}" class="card border-0 shadow-sm mb-3">
    <div class="card-body row g-2 align-items-end">
        <div class="col-md-2">
            <label for="case" class="form-label small fw-semibold">Case</label>
            <input id="case" name="case" type="text" maxlength="30" placeholder="CASE-12" value="{{ $filters['case'] ?? '' }}" class="form-control form-control-sm">
        </div>
        <div class="col-md-3">
            <label for="event" class="form-label small fw-semibold">Event</label>
            <select id="event" name="event" class="form-select form-select-sm">
                <option value="">All case events</option>
                @foreach ($events as $event)
                    <option value="{{ $event }}" @selected(($filters['event'] ?? null) === $event)>{{ $event }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3">
            <label for="client_id" class="form-label small fw-semibold">Client</label>
            <select id="client_id" name="client_id" class="form-select form-select-sm">
                <option value="">All clients</option>
                @foreach ($clients as $c)
                    <option value="{{ $c->id }}" @selected((string) ($filters['client_id'] ?? '') === (string) $c->id)>{{ $c->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <label for="from" class="form-label small fw-semibold">From</label>
            <input id="from" name="from" type="date" value="{{ $filters['from'] ?? '' }}" class="form-control form-control-sm">
        </div>
        <div class="col-md-2">
            <label for="to" class="form-label small fw-semibold">To</label>
            <input id="to" name="to" type="date" value="{{ $filters['to'] ?? '' }}" class="form-control form-control-sm">
        </div>
        <div class="col-12 d-flex gap-2">
            <button type="submit" class="btn btn-dark btn-sm">Filter</button>
            <a href="{{ route('audit.cases') }}" class="btn btn-outline-secondary btn-sm">Clear</a>
        </div>
    </div>
</form>

<div class="card border-0 shadow-sm">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th scope="col">Time (MYT)</th>
                        <th scope="col">Case</th>
                        <th scope="col">Client</th>
                        <th scope="col">User</th>
                        <th scope="col">Role</th>
                        <th scope="col">Event</th>
                        <th scope="col">Change</th>
                        <th scope="col">IP address</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($logs as $log)
                        @php($detail = \App\Support\AuditDetail::summarise($log))
                        <tr>
                            <td class="font-monospace text-nowrap" title="{{ $log->occurred_at?->format('d M Y H:i:s') }}">{{ $log->occurred_at?->format('d M H:i:s') }}</td>
                            <td class="text-nowrap">{{ $caseFor($log) ?? '—' }}</td>
                            <td>{{ $log->client_id ? ($clientCodes[$log->client_id] ?? '—') : 'Internal' }}</td>
                            <td>{{ $log->user_id ? ($people[$log->user_id] ?? '—') : 'System' }}</td>
                            <td>{{ \App\Enums\Role::tryFrom((string) $log->role)?->label() ?? '—' }}</td>
                            <td><span class="badge text-bg-light border font-monospace">{{ $log->event }}</span></td>
                            <td title="{{ $detail }}">{{ \Illuminate\Support\Str::limit($detail, 110) }}</td>
                            <td class="font-monospace">{{ $log->ip_address ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-body-secondary">No case events match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="mt-3">{{ $logs->links() }}</div>

        <p class="small text-body-secondary mt-2 mb-0">Every case change, response-target flag and incident change, taken from the hash-chained activity log. Entries are append-only and cannot be edited or deleted.</p>
    </div>
</div>
@endsection
