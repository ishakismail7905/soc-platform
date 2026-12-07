@extends('layouts.guest')

@section('title', 'This page has expired')

@section('content')
@include('errors.partials.card', ['code' => 419, 'heading' => 'This page has expired', 'text' => 'For security, forms stop working after a while. Go back, reload the page and try again.'])
@endsection
