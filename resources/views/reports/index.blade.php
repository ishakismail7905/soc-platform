@extends('layouts.app')

{{-- Reports (wireframe 16, FR-16). --}}

@section('section', 'Output')
@section('title', 'Reports')

@section('content')
@if ($errors->any())
    <div class="alert alert-danger py-2 small" role="alert">{{ $errors->first() }}</div>
@endif

<div class="row g-3 mb-3">
    <div class="col-xl-6">
        <div class="card"><div class="card-body small">
            <h2 class="card-title mb-3">Generate report</h2>
            {{-- Preview is a plain GET. "Generate PDF" turns the same form into a POST and brings the CSRF
                 token itself, so the token never ends up in the preview's address. --}}
            <form method="GET" action="{{ route('reports.index') }}">
                <label for="type" class="form-label fw-semibold">Report type</label>
                <select id="type" name="type" class="form-select form-select-sm mb-3 @error('type') is-invalid @enderror" @if ($errors->has('type')) aria-describedby="type-error" @endif>
                    @foreach ($types as $type)
                        <option value="{{ $type->value }}" @selected($form['type'] === $type->value)>{{ $type->option() }}</option>
                    @endforeach
                </select>
                <x-field-error name="type" />

                <div class="table-responsive">
                    <table aria-label="Report types" class="table table-sm align-middle">
                        <thead class="table-light"><tr><th scope="col">Type</th><th scope="col">Scope</th><th scope="col">Who can export</th></tr></thead>
                        <tbody>
                            @foreach ($types as $type)
                                <tr><td>{{ $type->option() }}</td><td>{{ $type->scope() }}</td><td>{{ $type->whoCanExport() }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label for="client_id" class="form-label fw-semibold">Client</label>
                        <select id="client_id" name="client_id" class="form-select form-select-sm @error('client_id') is-invalid @enderror" aria-describedby="client-help{{ $errors->has('client_id') ? ' client_id-error' : '' }}">
                            <option value="">Choose a client</option>
                            @foreach ($clients as $client)
                                <option value="{{ $client->id }}" @selected($form['client_id'] === (string) $client->id)>{{ $client->name }}</option>
                            @endforeach
                        </select>
                        <x-field-error name="client_id" />
                        <div id="client-help" class="form-text">Monthly client report only.</div>
                    </div>
                    <div class="col-md-4">
                        <label for="period" class="form-label fw-semibold">Period</label>
                        <input type="date" id="period" name="period" value="{{ $form['period'] }}" max="{{ now()->setTimezone(config('app.timezone'))->format('Y-m-d') }}"
                               class="form-control form-control-sm @error('period') is-invalid @enderror" aria-describedby="period-help{{ $errors->has('period') ? ' period-error' : '' }}">
                        <x-field-error name="period" />
                        <div id="period-help" class="form-text">Any day in it: that day, its Monday to Sunday week, or its month.</div>
                    </div>
                    <div class="col-md-4">
                        <label for="case" class="form-label fw-semibold">Case</label>
                        <input type="text" id="case" name="case" value="{{ $form['case'] }}" maxlength="30" placeholder="CASE-12"
                               class="form-control form-control-sm @error('case') is-invalid @enderror" aria-describedby="case-help{{ $errors->has('case') ? ' case-error' : '' }}">
                        <x-field-error name="case" />
                        <div id="case-help" class="form-text">Incident report only.</div>
                    </div>
                </div>

                <button type="submit" class="btn btn-outline-dark btn-sm">Preview</button>
                <button type="submit" formmethod="post" formaction="{{ route('reports.store') }}" name="_token" value="{{ csrf_token() }}" class="btn btn-dark btn-sm">Generate PDF</button>
            </form>
        </div></div>
    </div>

    <div class="col-xl-6">
        <div class="card"><div class="card-body">
            @if ($preview)
                <h2 class="card-title mb-1">Preview: {{ lcfirst($preview['label']) }}</h2>
                <p class="small text-body-secondary">{{ $preview['data']['clientName'] ?? 'Internal · not for the client' }}{{ $preview['period'] ? ' · '.$preview['period'] : '' }}</p>
                <div class="report-preview" tabindex="0" role="region" aria-label="Report preview">
                    @include($preview['view'], $preview['data'])
                </div>
            @else
                <h2 class="card-title mb-3">Preview</h2>
                <p class="small text-body-secondary mb-0">
                    Choose a report and press Preview to read it here first. Opening a preview is recorded in the activity log.
                    The monthly client report is sanitised: no internal notes, no raw logs, no other clients.
                </p>
            @endif
        </div></div>
    </div>
</div>

<div class="card"><div class="card-body">
    <h2 class="card-title mb-3">Generated reports</h2>
    <div class="table-responsive">
        <table aria-label="Generated reports" class="table table-sm align-middle small mb-0">
            <thead class="table-light"><tr>
                <th scope="col">Report</th><th scope="col">Scope</th><th scope="col">Period</th><th scope="col">Generated by</th><th scope="col">When (MYT)</th><th scope="col"><span class="visually-hidden">Download</span></th>
            </tr></thead>
            <tbody>
                @forelse ($reports as $report)
                    <tr>
                        <td>{{ $report->type->label() }}</td>
                        <td class="text-break">{{ $report->scopeLabel() }}</td>
                        <td>{{ $report->periodLabel() }}</td>
                        <td>{{ $report->generatedBy?->name ?? 'Schedule' }}</td>
                        <td class="text-nowrap">{{ $report->created_at->copy()->setTimezone(config('app.timezone'))->format('d M H:i') }}</td>
                        <td class="text-end"><a href="{{ route('reports.download', $report->id) }}" class="btn btn-outline-dark btn-sm">Download</a></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-body-secondary">No reports yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($reports->hasPages())
        <div class="mt-3">{{ $reports->links() }}</div>
    @endif
</div></div>
@endsection
