@extends('layouts.guest')

@section('title', 'Back soon')

@section('content')
@include('errors.partials.card', ['code' => 503, 'heading' => 'Back soon', 'text' => 'The system is being maintained. Try again in a few minutes.'])
@endsection
