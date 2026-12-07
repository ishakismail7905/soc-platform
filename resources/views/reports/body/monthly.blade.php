{{-- Monthly client report. The data holds PortalCase objects and totals only (FR-14, ReportContents). --}}
<h3 class="card-title">This month</h3>
<table aria-label="This month" class="table table-sm small">
    <tbody>
        <tr><th scope="row" class="fw-normal">Incidents opened</th><td>{{ $opened }}</td></tr>
        <tr><th scope="row" class="fw-normal">Incidents resolved</th><td>{{ $resolved }}</td></tr>
        <tr><th scope="row" class="fw-normal">Alerts received</th><td>{{ $alerts }} (month before: {{ $alertsBefore }})</td></tr>
    </tbody>
</table>

<h3 class="card-title">Alert trend</h3>
@include('reports.body.trend', ['stepHeading' => 'Days'])

<h3 class="card-title">Incidents opened, by severity</h3>
@include('reports.body.severity')

<h3 class="card-title">Response performance</h3>
<table aria-label="Response performance" class="table table-sm small">
    <tbody>
        <tr><th scope="row" class="fw-normal">Response targets met</th><td>{{ $targets['percent'] === null ? '—' : $targets['met'].' of '.$targets['judged'].' ('.$targets['percent'].'%)' }}</td></tr>
        <tr><th scope="row" class="fw-normal">Response targets breached</th><td>{{ $targets['judged'] - $targets['met'] }}</td></tr>
        <tr><th scope="row" class="fw-normal">Mean time to acknowledge</th><td>{{ $mtta }}</td></tr>
        <tr><th scope="row" class="fw-normal">Mean time to resolve</th><td>{{ $mttr }}</td></tr>
    </tbody>
</table>
<p class="small text-body-secondary">Targets count the incidents resolved this month; an incident meets them when it was both acknowledged and resolved in time. The mean times count the incidents opened this month.</p>

<h3 class="card-title">Incidents</h3>
@if ($cases->isEmpty())
    <p class="small">No incidents were opened or resolved this month.</p>
@else
    <table aria-label="Incidents" class="table table-sm small">
        <thead class="table-light"><tr>
            <th scope="col">Reference</th><th scope="col">Summary</th><th scope="col">Severity</th><th scope="col">Status</th><th scope="col">Opened</th><th scope="col">Last update</th>
        </tr></thead>
        <tbody>
            @foreach ($cases as $case)
                <tr>
                    <td>{{ $case->reference }}</td><td class="text-break">{{ $case->summary }}</td><td>{{ $case->severity->label() }}</td>
                    <td>{{ $case->status }}</td><td>{{ $case->openedAt->format('d M H:i') }}</td><td>{{ $case->lastUpdateAt->format('d M H:i') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($casesTotal > $cases->count())
        <p class="small">The newest {{ $cases->count() }} of {{ $casesTotal }} incidents are listed.</p>
    @endif
@endif

@php($summaries = $cases->filter(fn ($case) => $case->resolutionSummary !== null))
@if ($summaries->isNotEmpty())
    <h3 class="card-title">Resolution summaries</h3>
    @foreach ($summaries as $case)
        <h4 class="small fw-bold mb-1">{{ $case->reference }} · {{ $case->summary }}</h4>
        <p class="small text-pre-wrap text-break">{{ $case->resolutionSummary }}</p>
    @endforeach
@endif
<p class="small text-body-secondary">Times are MYT.</p>
