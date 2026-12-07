{{-- Daily and weekly summary: internal, all clients. --}}
<h3 class="card-title">Overview</h3>
<table aria-label="Overview" class="table table-sm small">
    <tbody>
        <tr><th scope="row" class="fw-normal">Alerts received</th><td>{{ $alerts }} (in {{ $incidents }} {{ $incidents === 1 ? 'incident' : 'incidents' }})</td></tr>
        <tr><th scope="row" class="fw-normal">Cases opened / resolved / closed</th><td>{{ $opened }} / {{ $resolved }} / {{ $closed }}</td></tr>
        <tr><th scope="row" class="fw-normal">Acknowledgement targets, cases opened</th><td>{{ $ackTargets['met'] }} met, {{ $ackTargets['breached'] }} breached</td></tr>
        <tr><th scope="row" class="fw-normal">Resolution targets, cases opened</th><td>{{ $resolveTargets['met'] }} met, {{ $resolveTargets['breached'] }} breached</td></tr>
        <tr><th scope="row" class="fw-normal">MTTA / MTTR, cases opened</th><td>{{ $mtta }} / {{ $mttr }}</td></tr>
    </tbody>
</table>

<h3 class="card-title">Alert trend</h3>
@include('reports.body.trend', ['stepHeading' => count($trend) === 7 ? 'Day' : 'Time (MYT)'])

<h3 class="card-title">Cases opened, by severity</h3>
@include('reports.body.severity')

<h3 class="card-title">Open and in-progress cases when this report was made, by severity</h3>
@include('reports.body.severity', ['severity' => $activeNow])

<h3 class="card-title">By client</h3>
@if ($clients === [])
    <p class="small">No activity.</p>
@else
    <table aria-label="By client" class="table table-sm small">
        <thead class="table-light"><tr><th scope="col">Client</th><th scope="col">Alerts</th><th scope="col">Cases opened</th><th scope="col">Cases resolved</th></tr></thead>
        <tbody>
            @foreach ($clients as $client)
                <tr><td class="text-break">{{ $client['name'] }}</td><td>{{ $client['alerts'] }}</td><td>{{ $client['opened'] }}</td><td>{{ $client['resolved'] }}</td></tr>
            @endforeach
        </tbody>
    </table>
@endif

@foreach ($top as $heading => $rows)
    @continue($rows === [])
    <h3 class="card-title">Top {{ $heading }}</h3>
    <table aria-label="Top {{ $heading }}" class="table table-sm small">
        <tbody>
            @foreach ($rows as $row)
                <tr><td class="text-break">{{ $row['label'] }}</td><td>{{ $row['count'] }}</td></tr>
            @endforeach
        </tbody>
    </table>
@endforeach

<h3 class="card-title">Cases opened</h3>
@if ($cases->isEmpty())
    <p class="small">None.</p>
@else
    <table aria-label="Cases opened" class="table table-sm small">
        <thead class="table-light"><tr>
            <th scope="col">Case</th><th scope="col">Title</th><th scope="col">Client</th><th scope="col">Severity</th><th scope="col">Status</th><th scope="col">Assigned to</th><th scope="col">Opened</th>
        </tr></thead>
        <tbody>
            @foreach ($cases as $case)
                <tr>
                    <td>{{ $case->reference() }}</td><td class="text-break">{{ $case->title }}</td><td class="text-break">{{ $case->client?->name ?? 'Internal (SOC Platform)' }}</td>
                    <td>{{ $case->severity->label() }}</td><td>{{ $case->status->label() }}</td><td>{{ $case->assignee?->name ?? 'Unassigned' }}</td>
                    <td>{{ $case->opened_at->copy()->setTimezone(config('app.timezone'))->format('d M H:i') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($casesTotal > $cases->count())
        <p class="small">The {{ $cases->count() }} most severe of {{ $casesTotal }} cases are listed.</p>
    @endif
@endif
<p class="small text-body-secondary">Times are MYT.</p>
