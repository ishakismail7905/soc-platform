@extends('layouts.app')

@section('section', 'Administration')
@section('title', 'Alert Sources & Ingestion')

@section('content')
@if (session('new_key'))
    <div class="alert alert-warning" role="alert">
        <strong>API key for {{ session('new_key_for') }}:</strong>
        <code class="fs-6 user-select-all text-break">{{ session('new_key') }}</code><br>
        <span class="small">Copy this key now. It will not be shown again: only its hash is stored.
            Put it in the source's configuration directly, never in email or chat.</span>
    </div>
@endif

@error('confirm')
    <div class="alert alert-danger py-2 small" role="alert">{{ $message }}</div>
@enderror

<div class="row g-3">
    <div class="col-xl-8">
        <div class="card h-100">
            <div class="card-body">
                <div class="d-flex align-items-center mb-3">
                    <h2 class="card-title mb-0 me-auto">Alert sources and API keys</h2>
                    <a href="{{ route('sources.create') }}" class="btn btn-dark btn-sm">+ Register source</a>
                </div>
                <div class="table-responsive">
                    <table aria-label="Alert sources and API keys" class="table table-sm align-middle mb-3">
                        <thead class="table-light">
                            <tr>
                                <th scope="col">Source</th>
                                <th scope="col">Client</th>
                                <th scope="col">Type</th>
                                <th scope="col">Key</th>
                                <th scope="col">Last alert</th>
                                <th scope="col">Status</th>
                                <th scope="col"><span class="visually-hidden">Manage</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($sources as $s)
                                <tr>
                                    <td class="text-nowrap">{{ $s->name }}</td>
                                    <td class="text-nowrap">{{ $s->client?->name ?? 'Internal' }}</td>
                                    <td class="small">{{ $s->type->label() }}</td>
                                    <td class="font-monospace small">{{ $s->is_internal ? 'in-process only' : $s->maskedKey() }}</td>
                                    <td class="text-nowrap">{{ $s->last_seen_at?->format('d M H:i') ?? '—' }}</td>
                                    <td>
                                        @if ($s->isRevoked())
                                            <span class="status status-off">Revoked</span>
                                        @else
                                            <span class="status status-on">Active</span>
                                        @endif
                                    </td>
                                    <td class="text-end">
                                        @unless ($s->is_internal || $s->isRevoked())
                                            <div class="dropdown">
                                                <button class="btn btn-outline-secondary btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">Manage</button>
                                                <div class="dropdown-menu dropdown-menu-end p-2">
                                                    <form method="POST" action="{{ route('sources.rotate', $s) }}" class="mb-2 pb-2 border-bottom">
                                                        @csrf
                                                        <div class="form-check small mb-1">
                                                            <input class="form-check-input" type="checkbox" name="confirm" value="yes" id="rotate-{{ $s->id }}" required>
                                                            <label class="form-check-label text-nowrap" for="rotate-{{ $s->id }}">Old key stops working now</label>
                                                        </div>
                                                        <button type="submit" class="btn btn-sm btn-outline-dark w-100">Rotate key</button>
                                                    </form>
                                                    <form method="POST" action="{{ route('sources.revoke', $s) }}">
                                                        @csrf
                                                        <div class="form-check small mb-1">
                                                            <input class="form-check-input" type="checkbox" name="confirm" value="yes" id="revoke-{{ $s->id }}" required>
                                                            <label class="form-check-label text-nowrap" for="revoke-{{ $s->id }}">Revoke for ever</label>
                                                        </div>
                                                        <button type="submit" class="btn btn-sm btn-outline-danger w-100">Revoke key (permanent)</button>
                                                    </form>
                                                </div>
                                            </div>
                                        @endunless
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="note-box">
                    A new key is shown once, then stored hashed. Each key belongs to one client, so every alert it
                    sends inherits that client. Manage = rotate or revoke. The SOC Platform source carries
                    the system's own security events and cannot be changed.
                </div>
            </div>
        </div>
    </div>

    <div class="col-xl-4">
        @if ($panel === 'create')
            @include('admin.sources.partials.form')
        @else
            @include('alerts.partials.upload-form')
        @endif
    </div>
</div>

@include('admin.sources.partials.error-log')
@endsection
