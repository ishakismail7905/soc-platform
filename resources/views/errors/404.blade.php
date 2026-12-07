@extends('layouts.guest')

@section('title', 'Page not found')

@section('content')
@include('errors.partials.card', ['code' => 404, 'heading' => 'Page not found', 'text' => 'This page does not exist. Check the address, or go back to your dashboard.'])
@endsection
