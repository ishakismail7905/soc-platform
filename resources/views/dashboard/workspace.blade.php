@extends('layouts.app')

{{-- My Workspace for SOC analysts (wireframe 04, FR-15): my cases and my clients' triage queue only. --}}

@section('section', 'Overview')
@section('title', 'My Workspace')

@section('content')
@if ($errors->any())
    <div class="alert alert-danger py-2 small" role="alert">{{ $errors->first() }}</div>
@endif

<div class="row row-cols-1 row-cols-sm-2 row-cols-xl-4 g-3 mb-3">
    <div class="col">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <div class="small text-body-secondary">My open cases</div>
            <div class="h3 fw-bold mb-0">{{ $counts['open'] }}</div>
        </div></div>
    </div>
    <div class="col">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <div class="small text-body-secondary">Waiting for my acknowledgment</div>
            <div class="h3 fw-bold mb-1">{{ $counts['waiting'] }}</div>
            @if ($firstWaiting)
                <div class="small text-body-secondary">{{ ucfirst($firstWaiting->severity->value) }} · {{ \App\Support\CaseTargetCell::for($firstWaiting, $now)->label }}</div>
            @endif
        </div></div>
    </div>
    <div class="col">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <div class="small text-body-secondary">Triage queue (my clients)</div>
            <div class="h3 fw-bold mb-1">{{ number_format($counts['triage']) }}</div>
            <div class="small text-body-secondary">New alerts, no rule matched</div>
        </div></div>
    </div>
    <div class="col">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <div class="small text-body-secondary">Resolved this week</div>
            <div class="h3 fw-bold mb-0">{{ $counts['resolved_this_week'] }}</div>
        </div></div>
    </div>
</div>

<div class="card border-0 shadow-sm mb-3"><div class="card-body">
    <div class="d-flex align-items-baseline mb-2">
        <h2 class="h6 fw-bold mb-0 me-auto">My assigned cases</h2>
        <span class="small text-body-secondary">Sorted by response target, the most urgent first</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle small mb-0">
            <thead class="table-light"><tr>
                <th scope="col">Case</th><th scope="col">Title</th><th scope="col">Severity</th><th scope="col">Client</th>
                <th scope="col">Target</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Action</span></th>
            </tr></thead>
            <tbody>
                @forelse ($cases as $case)
                    @php($cell = \App\Support\CaseTargetCell::for($case, $now))
                    <tr>
                        <td class="font-monospace text-nowrap">{{ $case->reference() }}</td>
                        <td>{{ $case->title }}</td>
                        <td><span class="badge {{ $case->severity->badgeClass() }}">{{ $case->severity->label() }}</span></td>
                        <td>{{ $case->client?->name ?? 'Internal' }}</td>
                        <td class="text-nowrap">
                            @if ($cell->alarm)
                                <span class="badge border border-2 border-dark text-dark fw-bold" title="{{ $cell->hint }}">{{ $cell->label }}</span>
                                <span class="visually-hidden">{{ $cell->hint }}</span>
                            @else
                                <span title="{{ $cell->hint }}">{{ $cell->label }}</span>
                            @endif
                        </td>
                        <td><span class="badge rounded-pill border text-body">{{ $case->status->label() }}</span></td>
                        <td class="text-end text-nowrap">
                            @if ($case->status === \App\Enums\CaseStatus::Open)
                                <form method="POST" action="{{ route('cases.acknowledge', $case->id) }}" class="d-inline">
                                    @csrf
                                    <button type="submit" class="btn btn-dark btn-sm">Acknowledge<span class="visually-hidden"> {{ $case->reference() }}</span></button>
                                </form>
                            @endif
                            <a href="{{ route('cases.show', $case->id) }}" class="btn btn-outline-dark btn-sm">Open<span class="visually-hidden"> {{ $case->reference() }}</span></a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-body-secondary">No open cases are assigned to you.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div></div>

<div class="card border-0 shadow-sm"><div class="card-body">
    <div class="d-flex align-items-center mb-2">
        <h2 class="h6 fw-bold mb-0 me-auto">Triage queue: unmatched New alerts for my clients</h2>
        <a href="{{ route('alerts.index') }}" class="btn btn-outline-dark btn-sm">Open alert queue</a>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle small mb-0">
            <thead class="table-light"><tr>
                <th scope="col">Alert</th><th scope="col">Received (MYT)</th><th scope="col">Source</th><th scope="col">Event</th>
                <th scope="col">Severity</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Action</span></th>
            </tr></thead>
            <tbody>
                @forelse ($triage as $alert)
                    <tr>
                        <td class="font-monospace text-nowrap">{{ $alert->reference() }}</td>
                        <td class="text-nowrap" title="{{ $alert->received_at->copy()->setTimezone(config('app.timezone'))->format('d M Y H:i') }} MYT">{{ $alert->received_at->copy()->setTimezone(config('app.timezone'))->format($alert->received_at->isToday() ? 'H:i' : 'd M H:i') }}</td>
                        <td>{{ $alert->source_tool }}</td>
                        <td>{{ $alert->event_type->label() }}</td>
                        <td><span class="badge {{ $alert->severity->badgeClass() }}">{{ $alert->severity->label() }}</span></td>
                        <td><span class="badge rounded-pill border text-body">New</span></td>
                        <td class="text-end"><a href="{{ route('alerts.show', $alert->id) }}" class="btn btn-outline-dark btn-sm">Review<span class="visually-hidden"> {{ $alert->reference() }}</span></a></td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-body-secondary">Nothing waiting: every new alert of your clients has been matched or triaged.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($counts['triage'] > $triage->count())
        <p class="small text-body-secondary mt-2 mb-0">Showing the newest {{ $triage->count() }} of {{ number_format($counts['triage']) }}. The alert queue has the rest.</p>
    @endif
</div></div>
@endsection
