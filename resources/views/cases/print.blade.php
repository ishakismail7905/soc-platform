<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $case->reference() }} · Print · Ardia Nexus SOC</title>
    @include('layouts.partials.icons')
    @vite(['resources/css/app.scss', 'resources/css/print.scss', 'resources/js/app.js'])
</head>
<body class="case-print">
@php
    $tz = config('app.timezone');
    $local = fn ($t) => $t?->copy()->setTimezone($tz)->format('d M Y H:i');
@endphp
<main class="container py-4">
    <div class="d-flex align-items-start gap-2 mb-3 no-print">
        <a href="{{ route('cases.show', $case->id) }}" class="btn btn-outline-dark btn-sm me-auto">Back to the case</a>
        <button type="button" class="btn btn-dark btn-sm" data-print>Print</button>
    </div>

    <p class="small text-body-secondary mb-1">Ardia Nexus SOC · Internal · not for the client</p>
    <h1 class="h4 fw-bold">{{ $case->reference() }} · {{ $case->title }}</h1>
    <p class="small mb-3">
        Severity: {{ $case->severity->label() }} · Status: {{ $case->status->label() }} ·
        {{ $case->client?->name ?? 'Internal (SOC Platform)' }} · Opened {{ $local($case->opened_at) }} MYT
    </p>

    <h2 class="card-title">Case details</h2>
    <table aria-label="Case details" class="table table-sm small">
        <tbody>
            <tr><th scope="row">Assigned analyst</th><td>{{ $case->assignee?->name ?? 'Unassigned' }}</td></tr>
            <tr><th scope="row">Assigned by / at</th><td>{{ $case->assignedBy?->name ?? '—' }} · {{ $local($case->assigned_at) ?? '—' }}</td></tr>
            <tr><th scope="row">Acknowledged</th><td>{{ $local($case->acknowledged_at) ?? 'Not yet' }}</td></tr>
            <tr><th scope="row">Acknowledge due</th><td>{{ $local($case->ack_due_at) ?? '—' }} ({{ $case->liveAckFlag()?->label() ?? '—' }})</td></tr>
            <tr><th scope="row">Resolve due</th><td>{{ $local($case->resolve_due_at) ?? '—' }} ({{ $case->liveResolveFlag()?->label() ?? '—' }})</td></tr>
            <tr><th scope="row">Client data involved</th><td>{{ $case->client_data_involved === null ? 'Not answered yet' : ($case->client_data_involved ? 'Yes' : 'No') }}</td></tr>
        </tbody>
    </table>

    <h2 class="card-title">Linked alerts</h2>
    @include('cases.partials.alerts-table')

    <h2 class="card-title mt-3">Timeline (oldest first, MYT)</h2>
    <ul class="small">
        @foreach ($timeline as $entry)
            <li>{{ $local($entry['at']) }} · {{ $entry['text'] }} · {{ $entry['who'] }}</li>
        @endforeach
    </ul>

    <h2 class="card-title">Evidence</h2>
    @if ($evidence->isEmpty())
        <p class="small">None.</p>
    @else
        <ul class="small">
            @foreach ($evidence as $file)
                <li>{{ $file->original_name }} · {{ \Illuminate\Support\Number::fileSize($file->size, 1) }} · SHA-256 <span class="font-monospace text-break">{{ $file->sha256 }}</span> · {{ $local($file->created_at) }} · {{ $file->user?->name }}</li>
            @endforeach
        </ul>
    @endif

    @if ($case->resolved_at)
        <h2 class="card-title">Resolution</h2>
        <dl class="small">
            <dt>Root cause</dt><dd class="text-pre-wrap">{{ $case->root_cause }}</dd>
            <dt>Resolution summary</dt><dd class="text-pre-wrap">{{ $case->resolution_summary }}</dd>
            <dt>Lessons learned</dt><dd class="text-pre-wrap">{{ $case->lessons_learned }}</dd>
            <dt>Resolved</dt><dd>{{ $local($case->resolved_at) }} MYT by {{ $case->resolvedBy?->name ?? '—' }}</dd>
        </dl>
    @endif

    <p class="small text-body-secondary mt-4 mb-0">Printed by {{ $printedBy->name }} on {{ now()->setTimezone($tz)->format('d M Y H:i') }} MYT.</p>
</main>
</body>
</html>
