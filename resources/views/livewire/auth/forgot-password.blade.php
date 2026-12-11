<div class="auth-form">
    @if (! $mailAvailable)
        <div class="alert alert-info" role="status">
            Tato instalace neodesílá e-maily. O nové heslo požádejte správce své organizace.
        </div>
    @elseif ($sent)
        <div class="alert alert-success" role="status">
            Pokud k adrese <strong>{{ $email }}</strong> patří aktivní účet, poslali jsme na ni odkaz pro nastavení
            nového hesla. Zkontrolujte i nevyžádanou poštu.
        </div>
    @else
        <p class="text-body-secondary">Zadejte e-mail svého účtu. Pošleme na něj jednorázový odkaz.</p>

        <form wire:submit="send" novalidate>
            <div class="mb-4">
                <label for="email" class="form-label">E-mail</label>
                <input wire:model="email" type="email" id="email" autocomplete="email" autofocus
                    class="form-control form-control-lg @error('email') is-invalid @enderror">
                @error('email') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>

            <button type="submit" class="btn btn-primary btn-lg w-100" wire:loading.attr="disabled" wire:target="send">
                Poslat odkaz
            </button>
        </form>
    @endif

    <p class="text-center mt-3 mb-0"><a href="{{ route('login') }}">Zpět na přihlášení</a></p>
</div>
