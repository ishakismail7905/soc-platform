@extends('layouts.guest')

@section('title', 'Access denied')

@section('content')
<div class="card text-center">
    <div class="card-body">
        <div class="h1 text-body-secondary mb-2">403</div>
        <h1 class="h5 mb-2">You don't have access to this page</h1>
        <p class="text-body-secondary small mb-4">
            Your role does not allow this action, or the record is outside your client scope.
        </p>
        <a href="{{ url('/') }}" class="btn btn-dark w-100">Back to my dashboard</a>
    </div>
</div>
@endsection