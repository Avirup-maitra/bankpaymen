@extends('errors.layout')
@section('code', '419')
@section('title', 'Session Timed Out')
@section('message', 'This page sat idle for a while, so your security token expired. No changes were saved — simply refresh the page or sign in again to continue safely.')
@section('actions')
    <a class="btn primary" href="{{ route('login') }}">Sign in again</a>
    <button type="button" class="btn" onclick="location.reload()">Reload Page</button>
@endsection
