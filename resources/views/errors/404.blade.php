@extends('errors.layout')
@section('code', '404')
@section('title', 'Page Not Found')
@section('message', 'We could not find the page or record you requested. It may have been moved, replaced, or the link may be outdated.')
@section('actions')
    <a class="btn primary" href="{{ url('/') }}">Go to Home</a>
    <button type="button" class="btn" onclick="history.back()">← Go Back</button>
@endsection
