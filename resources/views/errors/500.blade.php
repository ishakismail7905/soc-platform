@extends('layouts.guest')

@section('title', 'Something went wrong')

@section('content')
@include('errors.partials.card', ['code' => 500, 'heading' => 'Something went wrong', 'text' => 'The problem was recorded. Try again, and tell the Super Admin if it keeps happening.'])
@endsection
