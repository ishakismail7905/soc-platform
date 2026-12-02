@extends('layouts.app')

@section('section', 'Monitoring')
@section('title', $heading)

@section('content')
@if ($errors->any())
    <div class="alert alert-danger py-2 small" role="alert">{{ $errors->first() }}</div>
@endif

<form method="GET" action="{{ route('cases.index') }}" class="card border-0 shadow-sm mb-3">
    <div class="card-body row g-2 align-items-end">
        <div class="col-lg-3">
            <label for="q" class="form-label small fw-semibold">Search</label>
            <input id="q" name="q" value="{{ $filters['q'] ?? '' }}" class="form-control form-control-sm" maxlength="100" placeholder="Search case ID, title…">
        </div>
        <div class="col-6 col-lg">
            <label for="status" class="form-label small fw-semibold">Status</label>
            <select id="status" name="status" class="form-select form-select-sm">
                @foreach ($statuses as $value => $label)
                    <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-6 col-lg">
            <label for="severity" class="form-label small fw-semibold">Severity</label>
            <select id="severity" name="severity" class="form-select form-select-sm">
                <option value="">All</option>
                @foreach ($severities as $s)
                    <option value="{{ $s->value }}" @selected(($filters['severity'] ?? '') === $s->value)>{{ $s->label() }}</option>
                @endforeach
            </select>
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
            <label for="assigned" class="form-label small fw-semibold">Analyst</label>
            <select id="assigned" name="assigned" class="form-select form-select-sm">
                @if ($canAssign)
                    <option value="all" @selected($filters['assigned'] === 'all')>All</option>
                    <option value="unassigned" @selected($filters['assigned'] === 'unassigned')>Unassigned</option>
                    <option value="me" @selected($filters['assigned'] === 'me')>Assigned to me</option>
                    @foreach ($people as $p)
                        <option value="{{ $p->id }}" @selected($filters['assigned'] === (string) $p->id)>{{ $p->name }}</option>
                    @endforeach
                @else
                    <option value="me" @selected($filters['assigned'] === 'me')>Assigned to me</option>
                    <option value="all" @selected($filters['assigned'] === 'all')>All cases of my clients</option>
                    <option value="unassigned" @selected($filters['assigned'] === 'unassigned')>Unassigned</option>
                @endif
            </select>
        </div>
        <div class="col-6 col-lg">
            <label for="target" class="form-label small fw-semibold">Target</label>
            <select id="target" name="target" class="form-select form-select-sm">
                <option value="">Any</option>
                @foreach ($targets as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['target'] ?? '') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-12 d-flex gap-2">
            <button type="submit" class="btn btn-outline-dark btn-sm">Filter</button>
            <a href="{{ route('cases.index') }}" class="btn btn-outline-secondary btn-sm">Clear</a>
        </div>
    </div>
</form>

<div class="card border-0 shadow-sm">
    <div class="card-body">
        <div class="d-flex small text-body-secondary mb-2">
            <span class="me-auto">{{ $cases->total() }} {{ $cases->total() === 1 ? 'case' : 'cases' }}</span>
            <span>page {{ $cases->currentPage() }} of {{ max(1, $cases->lastPage()) }}</span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-2">
                <thead class="table-light">
                    <tr>
                        <th scope="col">Case</th>
                        <th scope="col">Title</th>
                        <th scope="col">Severity</th>
                        <th scope="col">Client</th>
                        <th scope="col">Alerts</th>
                        <th scope="col">Assigned to</th>
                        <th scope="col">Opened (MYT)</th>
                        <th scope="col">Response target</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($cases as $case)
                        @php($cell = \App\Support\CaseTargetCell::for($case, $now))
                        <tr>
                            <td class="font-monospace small text-nowrap">
                                @if (Route::has('cases.show'))
                                    <a href="{{ route('cases.show', $case->id) }}">{{ $case->reference() }}</a>
                                @else
                                    {{ $case->reference() }}
                                @endif
                            </td>
                            <td class="small">{{ $case->title }}</td>
                            <td><span class="badge {{ $case->severity->badgeClass() }}">{{ $case->severity->label() }}</span></td>
                            <td class="small">{{ $case->client?->name ?? 'Internal' }}</td>
                            <td class="small">{{ $case->alerts_count }}</td>
                            <td class="small">
                                @if ($canAssign && in_array($case->status, [\App\Enums\CaseStatus::Open, \App\Enums\CaseStatus::InProgress], true))
                                    @php($options = $assignees[(string) $case->client_id] ?? collect())
                                    <form method="POST" action="{{ route('cases.assign', $case->id) }}" class="d-flex gap-1">
                                        @csrf
                                        <label for="assignee-{{ $case->id }}" class="visually-hidden">Assign {{ $case->reference() }} to</label>
                                        <select id="assignee-{{ $case->id }}" name="assignee_id" class="form-select form-select-sm" required>
                                            <option value="">{{ $case->assignee ? $case->assignee->name : 'Unassigned' }}</option>
                                            @foreach ($options as $person)
                                                @continue($person->id === $case->assigned_to)
                                                <option value="{{ $person->id }}">{{ $person->name }}</option>
                                            @endforeach
                                        </select>
                                        <button type="submit" class="btn btn-dark btn-sm">{{ $case->assigned_to ? 'Reassign' : 'Assign' }}</button>
                                    </form>
                                @else
                                    {{ $case->assignee?->name ?? 'Unassigned' }}
                                @endif
                            </td>
                            <td class="small text-nowrap">{{ $case->opened_at->copy()->setTimezone(config('app.timezone'))->format('d M H:i') }}</td>
                            <td class="small text-nowrap">
                                @if ($cell->alarm)
                                    <span class="badge border border-2 border-dark text-dark fw-bold" title="{{ $cell->hint }}">{{ $cell->label }}</span>
                                    <span class="visually-hidden">{{ $cell->hint }}</span>
                                @else
                                    <span title="{{ $cell->hint }}">{{ $cell->label }}</span>
                                @endif
                            </td>
                            <td><span class="badge rounded-pill border text-body">{{ $case->status->label() }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="small text-body-secondary">No cases match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $cases->links() }}
    </div>
</div>
<p class="small text-body-secondary mt-2">Resolved cases wait here for IT Manager review. Analysts can change only the cases assigned to them.</p>
@endsection
