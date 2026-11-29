@extends('layouts.auth')

@section('title', 'První spuštění')

@section('auth-title')
    <h1>První spuštění</h1>
@endsection

@section('auth-info')
    <p>Vytvořte účet správce systému. Po dokončení již toto rozhraní nebude dostupné.</p>
@endsection

@section('content')
    <div class="auth-form">
        <h2 class="h4 mb-4">Vytvoření superadministrátora</h2>

        <form method="POST" action="{{ route('setup.store') }}">
            @csrf

            <div class="mb-3">
                <label for="name" class="form-label">Jméno</label>
                <input id="name" name="name" type="text" value="{{ old('name') }}"
                    class="form-control form-control-lg @error('name') is-invalid @enderror"
                    autocomplete="name" maxlength="255" required autofocus>
                @error('name')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>

            <div class="mb-3">
                <label for="email" class="form-label">Schválený e-mail</label>
                <input id="email" name="email" type="email" value="{{ old('email') }}"
                    class="form-control form-control-lg @error('email') is-invalid @enderror"
                    autocomplete="email" maxlength="255" required>
                @error('email')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>

            <div class="mb-3">
                <label for="setup_token" class="form-label">Instalační klíč</label>
                <input id="setup_token" name="setup_token" type="password"
                    class="form-control form-control-lg" autocomplete="off" required>
            </div>

            <div class="mb-3">
                <label for="password" class="form-label">Heslo</label>
                <input id="password" name="password" type="password"
                    class="form-control form-control-lg @error('password') is-invalid @enderror"
                    autocomplete="new-password" minlength="12" maxlength="72" required>
                <div class="form-text">Alespoň 12 znaků, velké a malé písmeno, číslice a speciální znak.</div>
                @error('password')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>

            <div class="mb-4">
                <label for="password_confirmation" class="form-label">Potvrzení hesla</label>
                <input id="password_confirmation" name="password_confirmation" type="password"
                    class="form-control form-control-lg" autocomplete="new-password" required>
            </div>

            <button type="submit" class="btn btn-primary btn-lg w-100">Dokončit instalaci</button>
        </form>
    </div>
@endsection
