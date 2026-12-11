<div class="row justify-content-center">
    <div class="col-md-8 col-lg-5">
        <div class="card">
            <div class="card-body p-4">
                <h1 class="h4 mb-3">Změna hesla</h1>

                @if ($mustChange)
                    <div class="alert alert-warning">Zvolte si vlastní heslo.</div>
                @endif

                @if ($isProtected)
                    <p class="mb-0">Heslo veřejného demonstračního účtu nelze v demu změnit.</p>
                @else
                    <form wire:submit="save" novalidate>
                        <div class="mb-3">
                            <label for="current_password" class="form-label">Současné heslo</label>
                            <input type="password" id="current_password" class="form-control @error('current_password') is-invalid @enderror" wire:model="current_password" autocomplete="current-password">
                            @error('current_password') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="mb-3">
                            <label for="password" class="form-label">Nové heslo</label>
                            <input type="password" id="password" class="form-control @error('password') is-invalid @enderror" wire:model="password" autocomplete="new-password">
                            @error('password') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="mb-4">
                            <label for="password_confirmation" class="form-label">Potvrzení nového hesla</label>
                            <input type="password" id="password_confirmation" class="form-control" wire:model="password_confirmation" autocomplete="new-password">
                        </div>
                        <button type="submit" class="btn btn-primary w-100" wire:loading.attr="disabled" wire:target="save">Změnit heslo</button>
                    </form>
                @endif
            </div>
        </div>
    </div>
</div>
