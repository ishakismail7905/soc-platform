@extends('layouts.app')

@section('section', 'Configuration')
@section('title', 'Correlation Rules')

@section('content')
@include('rules.partials.tabs', ['active' => 'whitelist'])

@if ($errors->remove->any())
    <div class="alert alert-danger py-2 small" role="alert">
        Removing a whitelist entry needs a reason. {{ $errors->remove->first() }}
    </div>
@endif

<div class="row g-3">
    <div class="col-xl-8">
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <h2 class="h6 fw-bold mb-3">Whitelist</h2>
                @include('rules.partials.whitelist-table', ['entries' => $entries, 'withRemove' => true])
                @include('rules.partials.whitelist-note')
                <p class="small text-body-secondary mb-0">Expired entries stop suppressing on their own. Removed entries leave this list; the Change history tab keeps the record.</p>
            </div>
        </div>
    </div>

    <div class="col-xl-4">
        <div class="card border-0 shadow-sm" id="add">
            <div class="card-body">
                <h2 class="h6 fw-bold mb-3">+ Add IP / CIDR</h2>

                @if ($errors->any())
                    <div class="alert alert-danger py-2 small" role="alert">
                        <ul class="mb-0 ps-3">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form method="POST" action="{{ route('rules.whitelist.store') }}" novalidate>
                    @csrf
                    <div class="mb-3">
                        <label for="cidr" class="form-label small fw-semibold">IP address or CIDR range</label>
                        <input id="cidr" name="cidr" value="{{ old('cidr') }}" class="form-control font-monospace @error('cidr') is-invalid @enderror"
                               maxlength="49" required placeholder="e.g. 192.0.2.20 or 192.0.2.0/28" aria-describedby="cidr_help">
                        <div id="cidr_help" class="form-text">/16 or narrower for IPv4, /48 or narrower for IPv6.</div>
                    </div>
                    <div class="mb-3">
                        <label for="label" class="form-label small fw-semibold">Label</label>
                        <input id="label" name="label" value="{{ old('label') }}" class="form-control @error('label') is-invalid @enderror"
                               maxlength="100" required placeholder="e.g. Approved vuln. scanner">
                    </div>
                    <div class="mb-3">
                        <label for="client_id" class="form-label small fw-semibold">Client</label>
                        <select id="client_id" name="client_id" class="form-select @error('client_id') is-invalid @enderror">
                            <option value="">All clients</option>
                            @foreach ($clients as $c)
                                <option value="{{ $c->id }}" @selected((string) old('client_id') === (string) $c->id)>{{ $c->name }} ({{ $c->code }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="expires_at" class="form-label small fw-semibold">Expires (optional)</label>
                        <input id="expires_at" name="expires_at" type="date" value="{{ old('expires_at') }}"
                               class="form-control @error('expires_at') is-invalid @enderror" aria-describedby="expires_help">
                        <div id="expires_help" class="form-text">Stops working at the end of this day (MYT). Leave empty for never.</div>
                    </div>
                    <div class="mb-3">
                        <label for="wl_reason" class="form-label small fw-semibold">Reason (required, audited)</label>
                        <input id="wl_reason" name="reason" value="{{ old('reason') }}" class="form-control @error('reason') is-invalid @enderror"
                               maxlength="500" required placeholder="e.g. quarterly scan agreed with Client B">
                    </div>
                    <button type="submit" class="btn btn-dark">Add to whitelist</button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
