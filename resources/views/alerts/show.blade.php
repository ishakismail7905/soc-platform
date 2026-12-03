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
                    ] + ($alert->triage_reason !== null ? [
                        'False positive reason' => $alert->triage_reason.' ('.($alert->triagedBy?->name ?? 'unknown').', '.$alert->triaged_at?->format('d M Y H:i').' MYT)',
                    ] : []))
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
                <ul class="list-unstyled small mb-0">
                    @foreach ($trace as [$step, $answer])
                        <li class="d-flex gap-3 py-1"><span class="me-auto">● {{ $step }}</span><strong class="text-end text-nowrap">{{ $answer }}</strong></li>
                    @endforeach
                </ul>
            </div>
        </div>

        @can('alerts.triage')
            @php($incident = $alert->incident)
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h2 class="h6 fw-bold mb-3">Analyst actions</h2>
                    @if ($errors->any())
                        <div class="alert alert-danger py-2 small" role="alert">{{ $errors->first() }}</div>
                    @endif
                    @if (in_array($alert->status, ['new', 'linked'], true))
                        <form method="POST" action="{{ route('alerts.false-positive', $alert->id) }}">
                            @csrf
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                                <button type="submit" class="btn btn-outline-dark btn-sm">Mark false positive</button>
                                @if ($incident)
                                    @if (Route::has('incidents.show'))
                                        <a href="{{ route('incidents.show', $incident->id) }}" class="btn btn-outline-dark btn-sm">Move to another incident</a>
                                    @else
                                        <span class="btn btn-outline-secondary btn-sm disabled" aria-disabled="true">Move to another incident</span>
                                    @endif
                                    @if ($incident->incidentCase && auth()->user()->can('cases.view'))
                                        <a href="{{ route('cases.show', $incident->incidentCase->id) }}" class="badge bg-dark text-decoration-none">Open {{ $incident->incidentCase->reference() }}</a>
                                    @else
                                        <span class="badge bg-dark">Open {{ $incident->incidentCase?->reference() ?? 'case' }}</span>
                                    @endif
                                    <span class="small text-body-secondary">@if (Route::has('incidents.show'))<a href="{{ route('incidents.show', $incident->id) }}">{{ $incident->reference() }}</a>@else{{ $incident->reference() }}@endif · {{ $incident->severity->label() }}</span>
                                @endif
                            </div>
                            <label for="reason" class="form-label small fw-semibold">Reason (required for false positive)</label>
                            <input id="reason" name="reason" value="{{ old('reason') }}" class="form-control form-control-sm @error('reason') is-invalid @enderror"
                                   required minlength="5" maxlength="500" placeholder="e.g. approved penetration test from this IP">
                        </form>
                    @elseif ($alert->status === 'suppressed')
                        <p class="small mb-0">Suppressed by the whitelist at ingestion. No triage is needed; remove the whitelist entry to stop suppressing this IP.</p>
                    @else
                        <p class="small mb-0">Already marked as a false positive.</p>
                    @endif
                    <p class="small text-body-secondary mt-2 mb-0">Every action is written to the audit trail.</p>
                </div>
            </div>
        @endcan
    </div>
</div>
@endsection
