@extends('layouts.app')

@section('section', 'Monitoring / Alert Queue')
@section('title', 'Upload alert file')

@section('content')
<div class="row">
    <div class="col-xl-6">
        @include('alerts.partials.upload-form')
        <p class="small text-body-secondary mt-3">
            Each row is checked on its own: valid alerts are stored, invalid rows are refused with their row number
            and the refusal is written to the activity log (FR-1, NFR-3). Rows the system already has are skipped.
        </p>
    </div>
</div>
@endsection
