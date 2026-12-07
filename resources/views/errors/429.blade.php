@extends('layouts.guest')

@section('title', 'Too many requests')

@section('content')
@include('errors.partials.card', ['code' => 429, 'heading' => 'Too many requests', 'text' => 'You have sent too many requests in a short time. Wait a minute and try again.'])
@endsection
