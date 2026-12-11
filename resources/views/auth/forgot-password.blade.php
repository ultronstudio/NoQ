@extends('layouts.auth')

@section('title', 'Zapomenuté heslo')

@section('auth-title')
    <h1>Zapomenuté heslo</h1>
@endsection

@section('content')
    <livewire:auth.forgot-password />
@endsection
