{{-- Incident report: one case with its full timeline, for staff. --}}
@php($local = fn ($t) => $t?->copy()->setTimezone(config('app.timezone'))->format('d M Y H:i'))
<h3 class="card-title text-break">{{ $case->reference() }} · {{ $case->title }}</h3>
<table aria-label="Case summary" class="table table-sm small">
    <tbody>
        <tr><th scope="row" class="fw-normal">Client</th><td class="text-break">{{ $case->client?->name ?? 'Internal (SOC Platform)' }}</td></tr>
        <tr><th scope="row" class="fw-normal">Severity / status</th><td>{{ $case->severity->label() }} / {{ $case->status->label() }}</td></tr>
        <tr><th scope="row" class="fw-normal">Opened</th><td>{{ $local($case->opened_at) }} by rule {{ $case->incident?->rule?->value ?? '—' }}{{ $case->reopened_count > 0 ? ' · reopened '.$case->reopened_count.' time(s)' : '' }}</td></tr>
        <tr><th scope="row" class="fw-normal">Assigned analyst</th><td>{{ $case->assignee?->name ?? 'Unassigned' }}</td></tr>
        <tr><th scope="row" class="fw-normal">Assigned by / at</th><td>{{ $case->assignedBy?->name ?? '—' }} / {{ $local($case->assigned_at) ?? '—' }}</td></tr>
        <tr><th scope="row" class="fw-normal">Client data involved</th><td>{{ $case->client_data_involved === null ? 'Not answered yet' : ($case->client_data_involved ? 'Yes' : 'No') }}</td></tr>
        <tr><th scope="row" class="fw-normal">Client notified</th><td>{{ $local($case->client_notified_at) ?? 'Not recorded' }}</td></tr>
    </tbody>
</table>

<h3 class="card-title">Response targets</h3>
<table aria-label="Response targets" class="table table-sm small">
    <thead class="table-light"><tr><th scope="col">Target</th><th scope="col">Due</th><th scope="col">Done</th><th scope="col">Result</th></tr></thead>
    <tbody>
        <tr><td>Acknowledge</td><td>{{ $local($case->ack_due_at) ?? '—' }}</td><td>{{ $local($case->acknowledged_at) ?? 'Not yet' }}</td><td>{{ $case->liveAckFlag()?->label() ?? '—' }}</td></tr>
        <tr><td>Resolve</td><td>{{ $local($case->resolve_due_at) ?? '—' }}</td><td>{{ $local($case->resolved_at) ?? 'Not yet' }}</td><td>{{ $case->liveResolveFlag()?->label() ?? '—' }}</td></tr>
    </tbody>
</table>

<h3 class="card-title">Linked alerts ({{ $alertsTotal }})</h3>
@if ($alerts->isEmpty())
    <p class="small">No alerts are linked to this case.</p>
@else
    <table aria-label="Linked alerts" class="table table-sm small">
        <thead class="table-light"><tr><th scope="col">Alert</th><th scope="col">Detected</th><th scope="col">Title</th><th scope="col">Asset</th><th scope="col">Source IP</th><th scope="col">Severity</th></tr></thead>
        <tbody>
            @foreach ($alerts as $alert)
                <tr>
                    <td>{{ $alert->reference() }}</td><td>{{ $local($alert->detected_at) }}</td><td class="text-break">{{ $alert->title }}</td>
                    <td class="text-break">{{ $alert->asset ?? '—' }}</td><td class="text-break">{{ $alert->source_ip ?? '—' }}</td><td>{{ $alert->severity->label() }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($alertsTotal > $alerts->count())
        <p class="small">The first {{ $alerts->count() }} of {{ $alertsTotal }} alerts are listed.</p>
    @endif
@endif

<h3 class="card-title">Timeline (oldest first)</h3>
<table aria-label="Timeline" class="table table-sm small">
    <thead class="table-light"><tr><th scope="col">Time</th><th scope="col">What happened</th><th scope="col">Who</th></tr></thead>
    <tbody>
        @foreach ($timeline as $entry)
            <tr><td>{{ $local($entry['at']) }}</td><td class="text-pre-wrap text-break">{{ $entry['text'] }}</td><td>{{ $entry['who'] }}</td></tr>
        @endforeach
    </tbody>
</table>

@if ($evidence->isNotEmpty())
    <h3 class="card-title">Evidence</h3>
    <table aria-label="Evidence" class="table table-sm small">
        <thead class="table-light"><tr><th scope="col">File</th><th scope="col">SHA-256</th><th scope="col">Added</th></tr></thead>
        <tbody>
            @foreach ($evidence as $file)
                <tr><td class="text-break">{{ $file->original_name }}</td><td class="text-break">{{ $file->sha256 }}</td><td>{{ $local($file->created_at) }} · {{ $file->user?->name }}</td></tr>
            @endforeach
        </tbody>
    </table>
@endif

<h3 class="card-title">Resolution</h3>
@if ($case->resolved_at)
    <h4 class="small fw-bold mb-1">Root cause</h4>
    <p class="small text-pre-wrap text-break">{{ $case->root_cause }}</p>
    <h4 class="small fw-bold mb-1">Resolution summary</h4>
    <p class="small text-pre-wrap text-break">{{ $case->resolution_summary }}</p>
    <h4 class="small fw-bold mb-1">Lessons learned</h4>
    <p class="small text-pre-wrap text-break">{{ $case->lessons_learned }}</p>
    <p class="small">Resolved {{ $local($case->resolved_at) }} by {{ $case->resolvedBy?->name ?? '—' }}{{ $case->closed_at ? '; closed '.$local($case->closed_at).' by '.($case->closedBy?->name ?? '—') : '' }}.</p>
@else
    <p class="small">Not resolved yet.</p>
@endif
<p class="small text-body-secondary">Times are MYT. Raw logs are not included.</p>
