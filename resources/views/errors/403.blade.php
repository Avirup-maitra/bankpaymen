@extends('errors.layout')
@section('code', '403')
@section('title', 'Access Denied')
@section('message', 'Your account does not have permission to view this page or perform this action. If you believe you need access, please contact your administrator.')
@section('actions')
    <a class="btn primary" href="{{ url('/') }}">Go to Home</a>
    <button type="button" class="btn" onclick="history.back()">← Go Back</button>
@endsection
