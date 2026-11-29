<div class="auth-form">
    <h2 class="h4 mb-4">Vytvoření superadministrátora</h2>

    <form wire:submit="complete" novalidate>

        <div class="mb-3">
            <label for="name" class="form-label">Jméno</label>
            <input id="name" wire:model="name" type="text"
                class="form-control form-control-lg @error('name') is-invalid @enderror"
                autocomplete="name" maxlength="255" required autofocus>
            @error('name')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>

        <div class="mb-3">
            <label for="email" class="form-label">Schválený e-mail</label>
            <input id="email" wire:model="email" type="email"
                class="form-control form-control-lg @error('email') is-invalid @enderror"
                autocomplete="email" maxlength="255" required>
            @error('email')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>

        <div class="mb-3">
            <label for="setup_token" class="form-label">Instalační klíč</label>
            <input id="setup_token" name="installation_key" wire:model="setupToken" type="text"
                class="form-control form-control-lg setup-token-field @error('setupToken') is-invalid @enderror"
                autocomplete="off" autocapitalize="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true" required>
            @error('setupToken')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>

        <div class="mb-3">
            <label for="password" class="form-label">Heslo</label>
            <input id="password" wire:model="password" type="password"
                class="form-control form-control-lg @error('password') is-invalid @enderror"
                autocomplete="new-password" minlength="12" maxlength="72" required>
            <div class="form-text">Alespoň 12 znaků, velké a malé písmeno, číslice a speciální znak.</div>
            @error('password')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>

        <div class="mb-4">
            <label for="password_confirmation" class="form-label">Potvrzení hesla</label>
            <input id="password_confirmation" wire:model="password_confirmation" type="password"
                class="form-control form-control-lg" autocomplete="new-password" required>
        </div>

        <button type="submit" class="btn btn-primary btn-lg w-100" wire:loading.attr="disabled" wire:target="complete">
            <span wire:loading.remove wire:target="complete">Dokončit instalaci</span>
            <span wire:loading wire:target="complete">Dokončování instalace…</span>
        </button>
    </form>
</div>
