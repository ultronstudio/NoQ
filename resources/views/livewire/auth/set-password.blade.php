<div class="auth-form">
    @if ($user === null)
        <div class="alert alert-warning" role="alert">
            Odkaz je neplatný, vypršel nebo už byl použit.
        </div>
        <p class="mb-0">
            {{ $invitation ? 'Požádejte správce o novou pozvánku.' : 'Vyžádejte si nový odkaz.' }}
        </p>
        <p class="mt-3 mb-0">
            @unless ($invitation) <a href="{{ route('password.request') }}" class="me-3">Poslat nový odkaz</a> @endunless
            <a href="{{ route('login') }}">Přihlášení</a>
        </p>
    @else
        <form wire:submit="save" novalidate>
            <div class="mb-3">
                <label for="username" class="form-label">Účet</label>
                <input type="email" id="username" class="form-control" value="{{ $user->email }}" autocomplete="username" readonly>
            </div>
            <div class="mb-3">
                <label for="password" class="form-label">Nové heslo</label>
                <input wire:model="password" type="password" id="password" autocomplete="new-password" autofocus
                    class="form-control form-control-lg @error('password') is-invalid @enderror">
                @error('password') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
            <div class="mb-4">
                <label for="password_confirmation" class="form-label">Heslo znovu</label>
                <input wire:model="password_confirmation" type="password" id="password_confirmation" autocomplete="new-password"
                    class="form-control form-control-lg">
            </div>
            <button type="submit" class="btn btn-primary btn-lg w-100" wire:loading.attr="disabled" wire:target="save">
                {{ $invitation ? 'Aktivovat účet' : 'Nastavit heslo' }}
            </button>
        </form>
    @endif
</div>
