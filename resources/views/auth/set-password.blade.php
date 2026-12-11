@extends('layouts.auth')

@section('title', $purpose === \App\Enums\AccountLinkPurpose::Invitation ? 'Aktivace účtu' : 'Nové heslo')

@section('auth-title')
    <h1>{{ $purpose === \App\Enums\AccountLinkPurpose::Invitation ? 'Aktivace účtu' : 'Nové heslo' }}</h1>
@endsection

@section('content')
    @auth
        <div class="auth-form">
            <div class="alert alert-warning">
                Jste přihlášeni jako <strong>{{ auth()->user()->email }}</strong>. Odkaz otevřete po odhlášení.
            </div>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="btn btn-primary btn-lg w-100">Odhlásit se</button>
            </form>
        </div>
    @else
        <livewire:auth.set-password :user-id="$userId" :purpose="$purpose->value" />
    @endauth
@endsection
