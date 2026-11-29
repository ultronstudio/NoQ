@extends('layouts.auth')

@section('title', 'Přihlášení')

@section('auth-title')
    <livewire:auth.time-welcome />
@endsection

@section('auth-info')
    {{--
        Tady není nic k vidění.
    --}}
@endsection

@section('content')
    @if (app(\App\Support\InstallationState::class)->isCompleted())
        <livewire:auth.login />
    @else
        <x-installation-notice />
    @endif
@endsection
