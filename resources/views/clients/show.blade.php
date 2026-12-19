@extends('layouts.app')

@section('section', 'Client')
@section('title', $client->name)

@section('content')
<div class="card">
    <div class="card-body">
        <dl class="row small mb-3">
            <dt class="col-sm-3 fw-normal text-body-secondary">Code</dt>
            <dd class="col-sm-9 font-monospace">{{ $client->code }}</dd>
            <dt class="col-sm-3 fw-normal text-body-secondary">Status</dt>
            <dd class="col-sm-9">{{ $client->is_active ? 'Active' : 'Inactive' }}</dd>
            <dt class="col-sm-3 fw-normal text-body-secondary">Client since</dt>
            <dd class="col-sm-9">{{ $client->created_at?->format('d M Y') }}</dd>
        </dl>
        <p class="small mb-0">
            @can('alerts.view')<a href="{{ route('alerts.index', ['client_id' => $client->id]) }}">Alerts for this client</a>@endcan
            @can('cases.view')<a href="{{ route('cases.index', ['client_id' => $client->id]) }}" class="ms-3">Cases for this client</a>@endcan
        </p>
    </div>
</div>
@endsection