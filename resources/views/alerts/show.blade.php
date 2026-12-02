@extends('layouts.app')

@section('section', 'Monitoring / Alert Queue')
@section('title', 'Alert Detail')

@section('content')
<div class="row g-3">
    <div class="col-xl-6">
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body">
                <div class="d-flex align-items-start gap-2 mb-2">
                    <h2 class="h6 fw-bold mb-0 me-auto">{{ $alert->reference() }} · {{ $alert->title }}</h2>
                    @include('alerts.partials.status', ['status' => $alert->status])
                </div>
                <dl class="small mb-0">
                    @php($rows = [
                        'Event time (source)' => $alert->detected_at_reported ?? $alert->detected_at->format('d M Y H:i:s').' MYT',
                        'Detected (MYT, UTC+8)' => $alert->detected_at->format('d M Y H:i:s'),
                        'Received (MYT, UTC+8)' => $alert->received_at->format('d M Y H:i:s'),
                        'Source tool' => $alert->source_tool.($alert->channel->value === 'api' && $alert->source ? ' (API key anx_'.$alert->source->key_prefix.')' : ' ('.$alert->channel->label().')'),
                        'Client · Asset' => ($alert->client?->name ?? 'Internal').' · '.$alert->asset.($alert->asset_type ? ' ('.$alert->asset_type->label().')' : ''),
                        'Event type / category' => $alert->event_type->label().($alert->category ? ' · '.$alert->category : ''),
                        'Username' => $alert->username ?? '—',
                        'Description' => $alert->description ?? '—',
                    ])
                    @foreach ($rows as $label => $value)
                        <div class="row py-2 border-bottom">
                            <dt class="col-sm-4 fw-normal text-body-secondary">{{ $label }}</dt>
                            <dd class="col-sm-8 mb-0 text-break">{{ $value }}</dd>
                        </div>
                    @endforeach
                    <div class="row py-2 border-bottom">
                        <dt class="col-sm-4 fw-normal text-body-secondary">Source → Destination</dt>
                        <dd class="col-sm-8 mb-0 font-monospace">@include('alerts.partials.flow')</dd>
                    </div>
                    <div class="row py-2">
                        <dt class="col-sm-4 fw-normal text-body-secondary">Severity (reported → normalised)</dt>
                        <dd class="col-sm-8 mb-0">{{ $alert->severity_reported ?? '—' }} → <span class="badge {{ $alert->severity->badgeClass() }}">{{ $alert->severity->label() }}</span></dd>
                    </div>
                </dl>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <div class="d-flex align-items-baseline gap-2 mb-2">
                    <h2 class="h6 fw-bold mb-0 me-auto">Raw log (stored unchanged, read-only)</h2>
                    <span class="small text-body-secondary">SHA-256</span>
                </div>
                <p class="small font-monospace text-body-secondary text-break mb-2">{{ $alert->raw_hash }}</p>
                <pre class="bg-light border rounded p-2 small mb-0 text-wrap text-break">{{ $alert->raw_payload }}</pre>
            </div>
        </div>
    </div>

    <div class="col-xl-6">
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body">
                <h2 class="h6 fw-bold mb-3">Processing trace (Figure 3.26)</h2>
                @php($first = match ($alert->channel->value) {
                    'api' => ['API key valid and within rate limit?', 'Yes'],
                    'upload' => ['Uploaded file accepted (CSV / JSON, IT Manager or Super Admin)?', 'Yes'],
                    'system' => ['Platform security event from the internal source?', 'Yes'],
                    default => ['Simulated alert from a registered source?', 'Yes'],
                })
                <ul class="list-unstyled small mb-0">
                    @foreach ([$first, ['All required fields present and well-formed?', 'Yes'], ['Normalised to MYT, severity, client and asset', 'Done']] as [$step, $answer])
                        <li class="d-flex py-1"><span class="me-auto">● {{ $step }}</span><strong>{{ $answer }}</strong></li>
                    @endforeach
                </ul>
                <p class="small text-body-secondary mt-2 mb-0">Whitelist, correlation rules R1 to R4 and case linking are added to this trace in Sprints 3 and 4.</p>
            </div>
        </div>
    </div>
</div>
@endsection
