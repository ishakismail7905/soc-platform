@extends('layouts.app')

@section('section', 'Administration')
@section('title', 'System Settings')

@section('content')
<nav aria-label="Settings sections">
    <ul class="nav nav-tabs mb-3">
        <li class="nav-item"><a class="nav-link" href="#retention">Data retention</a></li>
        <li class="nav-item"><a class="nav-link" href="#security">Account security</a></li>
        <li class="nav-item"><a class="nav-link" href="#portal">Client portal</a></li>
    </ul>
</nav>

@if (session('status'))
    <div class="alert alert-success py-2 small" role="status">{{ session('status') }}</div>
@endif

@foreach ([$errors->getBag('default'), $errors->getBag('portal')] as $bag)
    @if ($bag->any())
        <div class="alert alert-danger py-2 small" role="alert">
            Nothing was saved.
            <ul class="mb-0 ps-3">
                @foreach ($bag->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif
@endforeach

<div class="card mb-3" id="retention">
    <div class="card-body">
        <h2 class="card-title mb-3">Data retention (configurable)</h2>
        <form method="POST" action="{{ route('settings.retention') }}" novalidate>
            @csrf
            @method('PUT')
            <div class="table-responsive">
                <table aria-label="Data retention" class="table table-sm align-middle">
                    <thead class="table-light">
                        <tr>
                            <th scope="col">Data</th>
                            <th scope="col">Keep online</th>
                            <th scope="col">Then archive</th>
                            <th scope="col">Delete after</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <th scope="row" class="fw-normal">Raw alerts and raw logs</th>
                            <td>@include('settings.partials.number', ['field' => 'alerts_online_days', 'unit' => 'days', 'label' => 'Days alerts stay online'])</td>
                            <td>@include('settings.partials.number', ['field' => 'alerts_archive_years', 'unit' => 'years', 'label' => 'Years alerts stay archived'])</td>
                            <td class="small">End of archive period</td>
                        </tr>
                        <tr>
                            <th scope="row" class="fw-normal">Cases and their linked alerts</th>
                            <td>@include('settings.partials.number', ['field' => 'cases_years', 'unit' => 'years', 'label' => 'Years cases protect their alerts after closing'])</td>
                            <td>—</td>
                            <td class="small">Case records are never deleted. Their alerts stay online this long after the case ends.</td>
                        </tr>
                        <tr>
                            <th scope="row" class="fw-normal">User activity log and case audit trail</th>
                            <td class="small">Always online</td>
                            <td>—</td>
                            <td class="small">Never deleted (the minimum is 2 years)</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <label for="retention-reason" class="visually-hidden">Reason for changing the retention</label>
                <input id="retention-reason" name="reason" value="{{ old('alerts_online_days') !== null ? old('reason') : '' }}" maxlength="500" required
                       class="form-control form-control-sm w-auto flex-grow-1 @error('reason') is-invalid @enderror"
                       placeholder="Reason for the change (required, audited)" @if ($errors->has('reason')) aria-describedby="retention-reason-error" @endif>
                <x-field-error name="reason" id="retention-reason" />
                <button type="submit" class="btn btn-dark btn-sm">Save retention</button>
            </div>
        </form>
        <details class="small mt-3">
            <summary>View purge procedure</summary>
            <ol class="mt-2 mb-0">
                <li>Every day the scheduled job finds alerts older than the online period.</li>
                <li>It skips every alert linked to a case that is still open, or that ended less than the case period ago.</li>
                <li>The rest are written to a compressed archive file. Its SHA-256 hash is recorded and the file is read back and checked.</li>
                <li>Only then are those alerts deleted from the database, using an account the website itself does not have.</li>
                <li>Archive files are deleted when the archive period ends.</li>
            </ol>
        </details>
        <p class="small text-body-secondary mt-2 mb-0">Purges run as a scheduled job, follow the documented procedure and are written to the audit log.</p>
    </div>
</div>

<div class="row g-3">
    <div class="col-xl-6">
        <div class="card h-100" id="security">
            <div class="card-body">
                <h2 class="card-title mb-3">Account security</h2>
                <dl class="row small mb-2">
                    @foreach ($security as $name => $value)
                        <dt class="col-sm-5 fw-normal text-body-secondary">{{ $name }}</dt>
                        <dd class="col-sm-7">{{ $value }}</dd>
                    @endforeach
                </dl>
                <p class="small text-body-secondary mb-0">These values are fixed and cannot be changed from the website.</p>
            </div>
        </div>
    </div>
    <div class="col-xl-6">
        <div class="card h-100" id="portal">
            <div class="card-body">
                <div class="d-flex align-items-center gap-2 mb-2">
                    <h2 class="card-title mb-0">Client portal</h2>
                    <span class="status {{ $commentsEnabled ? 'status-on' : 'status-off' }}">Comments {{ $commentsEnabled ? 'on' : 'off' }}</span>
                </div>
                <p class="small text-body-secondary mb-2">When comments are on, Client Viewers can write to Ardia Nexus on their own incidents. When off, earlier comments stay readable.</p>
                <form method="POST" action="{{ route('settings.portal') }}" class="d-flex flex-wrap gap-2" novalidate>
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="comments_enabled" value="{{ $commentsEnabled ? '0' : '1' }}">
                    <label for="portal-reason" class="visually-hidden">Reason for turning comments {{ $commentsEnabled ? 'off' : 'on' }}</label>
                    <input id="portal-reason" name="reason" maxlength="500" required placeholder="Reason (required, audited)"
                           class="form-control form-control-sm w-auto flex-grow-1 {{ $errors->portal->has('reason') ? 'is-invalid' : '' }}" @if ($errors->portal->has('reason')) aria-describedby="portal-reason-error" @endif>
                    <x-field-error name="reason" id="portal-reason" bag="portal" />
                    <button type="submit" class="btn btn-outline-dark btn-sm">Turn comments {{ $commentsEnabled ? 'off' : 'on' }}</button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
