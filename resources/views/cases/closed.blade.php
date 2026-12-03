@extends('layouts.app')

@section('section', 'Read-only')
@section('title', 'Closed Cases')

@section('content')
<div class="alert alert-light border small py-2" role="note">
    Read-only view. The Auditor can open closed cases to check how incidents were handled, but cannot edit, reopen, assign or comment. Export is limited to audit trail extracts (Table 3.2).
</div>

@if ($errors->any())
    <div class="alert alert-danger py-2 small" role="alert">{{ $errors->first() }}</div>
@endif

<form method="GET" action="{{ route('cases.closed') }}" class="card border-0 shadow-sm mb-3">
    <div class="card-body row g-2 align-items-end">
        <div class="col-md-3">
            <label for="q" class="form-label small fw-semibold">Search</label>
            <input id="q" name="q" type="search" maxlength="100" placeholder="Case ID or title" value="{{ $filters['q'] ?? '' }}" class="form-control form-control-sm">
        </div>
        <div class="col-md-2">
            <label for="closed" class="form-label small fw-semibold">Closed</label>
            <select id="closed" name="closed" class="form-select form-select-sm">
                @foreach (\App\Http\Requests\ClosedCaseFilterRequest::PERIODS as $value => $label)
                    <option value="{{ $value }}" @selected($period === (string) $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <label for="client_id" class="form-label small fw-semibold">Client</label>
            <select id="client_id" name="client_id" class="form-select form-select-sm">
                <option value="">All clients</option>
                @foreach ($clients as $c)
                    <option value="{{ $c->id }}" @selected((string) ($filters['client_id'] ?? '') === (string) $c->id)>{{ $c->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <label for="severity" class="form-label small fw-semibold">Severity</label>
            <select id="severity" name="severity" class="form-select form-select-sm">
                <option value="">All severities</option>
                @foreach ($severities as $s)
                    <option value="{{ $s->value }}" @selected(($filters['severity'] ?? null) === $s->value)>{{ ucfirst($s->value) }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <label for="target" class="form-label small fw-semibold">Target</label>
            <select id="target" name="target" class="form-select form-select-sm">
                <option value="">Met or breached</option>
                @foreach (\App\Http\Requests\ClosedCaseFilterRequest::TARGETS as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['target'] ?? null) === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-1 d-flex gap-2">
            <button type="submit" class="btn btn-dark btn-sm">Filter</button>
        </div>
    </div>
</form>

<div class="card border-0 shadow-sm mb-3">
    <div class="card-body">
        <div class="d-flex align-items-baseline mb-2">
            <h2 class="h6 fw-bold me-auto mb-0">Closed cases</h2>
            <span class="small text-body-secondary">{{ $cases->count() }} of {{ $cases->total() }}</span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th scope="col">Case</th>
                        <th scope="col">Title</th>
                        <th scope="col">Severity</th>
                        <th scope="col">Client</th>
                        <th scope="col">Closed (MYT)</th>
                        <th scope="col">Closed by</th>
                        <th scope="col">Response targets</th>
                        <th scope="col"><span class="visually-hidden">Open</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($cases as $case)
                        <tr @class(['table-active' => $selected?->id === $case->id])>
                            <td class="font-monospace text-nowrap">{{ $case->reference() }}</td>
                            <td>{{ $case->title }}</td>
                            <td><span class="badge {{ $case->severity->badgeClass() }}">{{ $case->severity->label() }}</span></td>
                            <td>{{ $case->client?->name ?? 'Internal' }}</td>
                            <td class="text-nowrap">{{ $case->closed_at?->format('d M H:i') }}</td>
                            <td>{{ $case->closedBy?->name ?? '—' }}</td>
                            <td>{{ $targetsFor($case) }}</td>
                            <td class="text-end"><a class="btn btn-outline-dark btn-sm" href="{{ route('cases.closed', array_merge(request()->except('case'), ['case' => $case->id])) }}">View</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-body-secondary">No closed cases match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3">{{ $cases->links() }}</div>
    </div>
</div>

@if ($selected)
    <div class="row g-3">
        <div class="col-xl-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body small">
                    <div class="d-flex align-items-start gap-2 mb-2">
                        <h2 class="h6 fw-bold me-auto mb-0">{{ $selected->reference() }} · {{ $selected->title }}</h2>
                        <span class="badge {{ $selected->severity->badgeClass() }}">{{ $selected->severity->label() }}</span>
                        <span class="badge text-bg-light border">Closed</span>
                    </div>

                    <ul class="list-unstyled mb-3">
                        @foreach ($timeline as $entry)
                            <li class="mb-1"><span class="fw-semibold text-nowrap">{{ $entry['at']->copy()->setTimezone(config('app.timezone'))->format('d M H:i') }}</span> · {{ $entry['text'] }} <span class="text-body-secondary">({{ $entry['who'] }})</span></li>
                        @endforeach
                    </ul>

                    <dl class="row mb-0">
                        <dt class="col-sm-4 fw-normal text-body-secondary">Client</dt>
                        <dd class="col-sm-8">{{ $selected->client?->name ?? 'Internal (SOC platform)' }}</dd>
                        <dt class="col-sm-4 fw-normal text-body-secondary">Root cause</dt>
                        <dd class="col-sm-8">{{ $selected->root_cause ?? '—' }}</dd>
                        <dt class="col-sm-4 fw-normal text-body-secondary">Resolution summary</dt>
                        <dd class="col-sm-8">{{ $selected->resolution_summary ?? '—' }}</dd>
                        <dt class="col-sm-4 fw-normal text-body-secondary">Lessons learned</dt>
                        <dd class="col-sm-8">{{ $selected->lessons_learned ?? '—' }}</dd>
                        <dt class="col-sm-4 fw-normal text-body-secondary">Client data involved</dt>
                        <dd class="col-sm-8">
                            {{ $selected->client_data_involved === null ? 'Not recorded' : ($selected->client_data_involved ? 'Yes' : 'No') }}
                            @if ($selected->client_notified_at)
                                · client notified {{ $selected->client_notified_at->copy()->setTimezone(config('app.timezone'))->format('d M Y H:i') }} MYT{{ $selected->clientNotifiedBy ? ' (recorded by '.$selected->clientNotifiedBy->name.')' : '' }}
                            @endif
                        </dd>
                    </dl>
                </div>
            </div>
        </div>

        <div class="col-xl-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body small">
                    <div class="d-flex align-items-center mb-2">
                        <h2 class="h6 fw-bold me-auto mb-0">Case audit trail</h2>
                        @can('audit.export')
                            <a class="btn btn-dark btn-sm" href="{{ route('cases.closed.export', ['case' => $selected->id]) }}">Export extract (CSV)</a>
                        @endcan
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle small mb-2">
                            <thead class="table-light">
                                <tr>
                                    <th scope="col">Time (MYT)</th>
                                    <th scope="col">User</th>
                                    <th scope="col">Event</th>
                                    <th scope="col">Change</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($trail->reverse() as $log)
                                    <tr>
                                        <td class="text-nowrap">{{ $log->occurred_at?->format('d M H:i') }}</td>
                                        <td>{{ $log->user?->name ?? 'System' }}</td>
                                        <td class="font-monospace">{{ $log->event }}</td>
                                        <td>{{ \App\Support\AuditDetail::summarise($log) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="text-body-secondary mb-0">Append-only. No edit, reopen or comment controls are shown to this role.</p>
                </div>
            </div>
        </div>
    </div>
@endif
@endsection
