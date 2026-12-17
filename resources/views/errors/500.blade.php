@extends('errors.layout')
@section('code', '500')
@section('title', 'Something Went Wrong')
@section('message', 'An unexpected server error occurred while loading this page. Your saved data and reconciliations remain safe — please try again in a moment or contact IT support.')
@section('actions')
    <button type="button" class="btn primary" onclick="location.reload()">Try Again</button>
    <a class="btn" href="{{ url('/') }}">Go to Home</a>
@endsection
