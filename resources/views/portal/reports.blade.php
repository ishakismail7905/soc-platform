@extends('layouts.app')

{{-- Monthly Reports for Client Viewers (wireframe 17): their own client's PDFs. --}}

@section('section', 'My Organisation')
@section('title', 'Monthly Reports')

@section('content')
<div class="card border-0 shadow-sm"><div class="card-body">
    <h2 class="h6 fw-bold mb-3">Monthly reports for {{ $clientName }}</h2>
    @include('portal.partials.report-list')
    @include('portal.partials.not-shown')
</div></div>
@endsection
