@extends('layouts.app')

{{-- Monthly Reports for Client Viewers (wireframe 17): their own client's PDFs. --}}

@section('section', 'My Organisation')
@section('title', 'Monthly Reports')

@section('content')
<div class="card"><div class="card-body">
    <h2 class="card-title mb-3">Monthly reports for {{ $clientName }}</h2>
    @include('portal.partials.report-list')
    @include('portal.partials.not-shown')
</div></div>
@endsection
