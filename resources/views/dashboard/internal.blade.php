@extends('layouts.app')

{{-- SOC dashboard for the IT Manager and Super Admin (wireframe 03, FR-15). The escalation banner above
     comes from the layout (Sprint 4). Charts read their numbers from JSON data blocks, which the browser
     never executes, and are drawn by resources/js/charts.js (CSP: script-src 'self'). Every charted
     number is also printed as text, for no-JS use and screen readers. --}}

@section('section', 'Overview')
@section('title', 'Dashboard')

@section('content')
@if ($filterClient)
    <p class="small text-body-secondary mb-2">Showing {{ $filterClient->name }} only. Choose "All clients" from the client chip at the top to see everything.</p>
@endif

<div class="row row-cols-1 row-cols-sm-2 row-cols-lg-3 row-cols-xxl-5 g-3 mb-3">
    <div class="col">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <div class="small text-body-secondary">Open cases</div>
            <div class="h3 fw-bold mb-1">{{ number_format($bySeverity['total']) }}</div>
            <div class="small text-body-secondary">{{ $bySeverity['critical'] }} Crit · {{ $bySeverity['high'] }} High · {{ $bySeverity['medium'] }} Med · {{ $bySeverity['low'] }} Low</div>
        </div></div>
    </div>
    <div class="col">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <div class="small text-body-secondary">Near / breached target</div>
            <div class="h3 fw-bold mb-1">{{ $targets['near'] }} / {{ $targets['breached'] }}</div>
            <div class="small text-body-secondary">&ge; {{ config('soc.targets.near_percent') }}% used / past target</div>
        </div></div>
    </div>
    <div class="col">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <div class="small text-body-secondary">Alerts (24 h)</div>
            <div class="h3 fw-bold mb-1">{{ number_format($alerts24h['alerts']) }}</div>
            <div class="small text-body-secondary">grouped into {{ number_format($alerts24h['incidents']) }} {{ \Illuminate\Support\Str::plural('incident', $alerts24h['incidents']) }}</div>
        </div></div>
    </div>
    <div class="col">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <div class="small text-body-secondary"><abbr title="Mean time to acknowledge">MTTA</abbr></div>
            <div class="h3 fw-bold mb-1">{{ \App\Services\DashboardMetrics::duration($times['mtta']) }}</div>
            <div class="small text-body-secondary">last 7 days</div>
        </div></div>
    </div>
    <div class="col">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <div class="small text-body-secondary"><abbr title="Mean time to resolve">MTTR</abbr></div>
            <div class="h3 fw-bold mb-1">{{ \App\Services\DashboardMetrics::duration($times['mttr']) }}</div>
            <div class="small text-body-secondary">last 7 days</div>
        </div></div>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <div class="d-flex align-items-center gap-2 mb-3">
                <h2 class="h6 fw-bold mb-0 me-auto">Alert volume, grouped by correlation</h2>
                <nav class="btn-group btn-group-sm" aria-label="Chart period">
                    <a href="{{ route('dashboard', ['range' => '24h']) }}" class="btn {{ $range === '24h' ? 'btn-dark' : 'btn-outline-dark' }}" @if ($range === '24h') aria-current="true" @endif>24 h</a>
                    <a href="{{ route('dashboard', ['range' => '7d']) }}" class="btn {{ $range === '7d' ? 'btn-dark' : 'btn-outline-dark' }}" @if ($range === '7d') aria-current="true" @endif>7 days</a>
                </nav>
            </div>
            <div class="chart-box">
                <canvas data-chart="alert-volume" data-chart-source="chart-alert-volume" role="img"
                        aria-label="Line chart: alerts received against incidents after correlation, {{ $range === '24h' ? 'per hour over the last 24 hours' : 'per day over the last 7 days' }}. The numbers are in the table below."></canvas>
            </div>
            <script type="application/json" id="chart-alert-volume">@json($volume)</script>
            <details class="small mt-2">
                <summary>Numbers behind this chart</summary>
                <div class="table-responsive">
                    <table class="table table-sm small mb-0 mt-2">
                        <thead><tr><th scope="col">{{ $range === '24h' ? 'Hour (MYT)' : 'Day' }}</th><th scope="col">Alerts received</th><th scope="col">Incidents after correlation</th></tr></thead>
                        <tbody>
                            @foreach ($volume['labels'] as $i => $label)
                                <tr><td>{{ $label }}</td><td>{{ $volume['alerts'][$i] }}</td><td>{{ $volume['incidents'][$i] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        </div></div>
    </div>
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <h2 class="h6 fw-bold mb-3">Open cases by severity</h2>
            <div class="chart-box">
                <canvas data-chart="severity" data-chart-source="chart-severity" role="img"
                        aria-label="Bar chart of open cases by severity: {{ $bySeverity['critical'] }} Critical, {{ $bySeverity['high'] }} High, {{ $bySeverity['medium'] }} Medium, {{ $bySeverity['low'] }} Low."></canvas>
            </div>
            <script type="application/json" id="chart-severity">@json($severityChart)</script>
            <ul class="list-inline small text-body-secondary mt-2 mb-0">
                @foreach ($severityChart['labels'] as $i => $label)
                    <li class="list-inline-item">{{ $label }}: {{ $severityChart['values'][$i] }}</li>
                @endforeach
            </ul>
        </div></div>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-xl-7">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <div class="d-flex align-items-baseline mb-2">
                <h2 class="h6 fw-bold mb-0 me-auto">Cases near or past response target</h2>
                <span class="small text-body-secondary me-2">Critical &amp; High first</span>
                <a class="small" href="{{ route('cases.index', ['target' => 'attention', 'assigned' => 'all']) }}">View all</a>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle small mb-0">
                    <thead class="table-light"><tr>
                        <th scope="col">Case</th><th scope="col">Severity</th><th scope="col">Client</th>
                        <th scope="col">Analyst</th><th scope="col">Target</th><th scope="col">Status</th>
                    </tr></thead>
                    <tbody>
                        @forelse ($attention as $case)
                            @php($cell = \App\Support\CaseTargetCell::for($case, $now))
                            <tr>
                                <td class="font-monospace text-nowrap"><a href="{{ route('cases.show', $case->id) }}">{{ $case->reference() }}</a></td>
                                <td><span class="badge {{ $case->severity->badgeClass() }}">{{ $case->severity->label() }}</span></td>
                                <td>{{ $case->client?->name ?? 'Internal' }}</td>
                                <td>{{ $case->assignee?->name ?? 'Unassigned' }}</td>
                                <td class="text-nowrap">
                                    <span class="badge border border-2 border-dark text-dark fw-bold" title="{{ $cell->hint }}">{{ $cell->label }}</span>
                                    <span class="visually-hidden">{{ $cell->hint }}</span>
                                </td>
                                <td><span class="badge rounded-pill border text-body">{{ $case->status->label() }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-body-secondary">No case is near or past its response target.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div></div>
    </div>
    <div class="col-xl-5">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <h2 class="h6 fw-bold mb-2">Analyst workload</h2>
            <div class="table-responsive">
                <table class="table table-sm align-middle small mb-0">
                    <thead class="table-light"><tr>
                        <th scope="col">Analyst</th><th scope="col">Open</th><th scope="col">In progress</th>
                        <th scope="col"><abbr title="Mean time to acknowledge, cases opened in the last 7 days">MTTA</abbr></th>
                        <th scope="col"><abbr title="Mean time to resolve, cases opened in the last 7 days">MTTR</abbr></th>
                    </tr></thead>
                    <tbody>
                        @forelse ($workload as $row)
                            <tr>
                                <td>{{ $row['name'] }}</td>
                                <td>{{ $row['open'] }}</td>
                                <td>{{ $row['in_progress'] }}</td>
                                <td>{{ \App\Services\DashboardMetrics::duration($row['mtta']) }}</td>
                                <td>{{ \App\Services\DashboardMetrics::duration($row['mttr']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-body-secondary">No SOC analysts for these clients yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div></div>
    </div>
</div>

<div class="row g-3">
    @foreach ([
        ['Top source IPs', $topIps, true],
        ['Top event types', $topEvents, false],
    ] as [$heading, $rows, $mono])
        <div class="col-md-4">
            <div class="card border-0 shadow-sm h-100"><div class="card-body">
                <h2 class="h6 fw-bold mb-2">{{ $heading }}</h2>
                @include('dashboard.partials.top-list', ['rows' => $rows, 'mono' => $mono])
            </div></div>
        </div>
    @endforeach
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <h2 class="h6 fw-bold mb-2">Most affected clients / assets</h2>
            @if ($topClients)
                @include('dashboard.partials.top-list', ['rows' => $topClients, 'mono' => false])
                <hr class="my-2">
            @endif
            @include('dashboard.partials.top-list', ['rows' => $topAssets, 'mono' => true])
        </div></div>
    </div>
</div>
<p class="small text-body-secondary mt-2 mb-0">Top lists count alerts received in the last 7 days.</p>
@endsection
