<div>
    <div class="d-flex align-items-center gap-2 flex-wrap mb-4">
        <h1 class="h2 mb-0 text-break">{{ $organization->name }}</h1>
        <span class="badge {{ $organization->status->badge() }}">{{ $organization->status->label() }}</span>
        @foreach ($counts as $label => $value)
            <span class="small text-body-secondary">{{ $label }}: {{ $value }}</span>
        @endforeach
        <x-reason-button method="enter" class="btn-sm btn-outline-primary ms-auto" title="Vstoupit do organizace?"
            text="Uvidíte a budete moci spravovat její data. Vstup i odchod se zapíší do jejích záznamů."
            :reasons="['Podpora na žádost organizace', 'Řešení technické závady', 'Nastavení pilotního provozu']" confirm="Vstoupit">Vstoupit do organizace</x-reason-button>
    </div>

    @if ($isProtected)
        <div class="alert alert-info">Demonstrační organizaci nelze v demu měnit.</div>
    @endif

    <div class="card mb-4">
        <div class="card-body">
            <h2 class="h6 mb-3">Nastavení</h2>
            <form wire:submit="save" novalidate>
                <x-organization-fields :timezones="$timezones" :has-logo="$hasLogo" :organization="$organization" />
                <div class="row g-3 mt-0">
                    <div class="col-md-6">
                        <label for="org-slug" class="form-label">Zkratka v adresách</label>
                        <input type="text" id="org-slug" class="form-control @error('slug') is-invalid @enderror" wire:model="slug" maxlength="60">
                        @error('slug') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>
                    <div class="col-md-6">
                        <label for="org-pilot" class="form-label">Pilotní provoz do (včetně)</label>
                        <input type="date" id="org-pilot" class="form-control @error('pilotEndsOn') is-invalid @enderror" wire:model="pilotEndsOn">
                        <div class="form-text">Prázdné = bez omezení. Po tomto dni se organizace pozastaví.</div>
                        @error('pilotEndsOn') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>
                </div>
                @unless ($isProtected)
                    <button type="submit" class="btn btn-primary mt-3" wire:loading.attr="disabled" wire:target="save, logo">Uložit</button>
                @endunless
            </form>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-body">
            <h2 class="h6 mb-3">Správci organizace</h2>

            @if ($added)
                <div class="alert {{ $added['status'] === null || $added['status'] === \App\Enums\AccountMailStatus::Sent ? 'alert-success' : 'alert-warning' }}" role="alert">
                    <strong>{{ $added['email'] }}</strong> je správcem organizace. {{ $added['status']?->label() }}
                </div>
                <x-hand-over-link :url="$added['url']" />
            @endif

            @forelse ($admins as $membership)
                <div class="d-flex justify-content-between align-items-center gap-2 mb-2" wire:key="admin-{{ $membership->id }}">
                    <span class="text-break">{{ $membership->user->name }}
                        <span class="text-body-secondary">{{ $membership->user->email }}</span>
                        <x-account-status :user="$membership->user" />
                    </span>
                    <x-confirm-button action="demoteAdmin({{ $membership->user_id }})" class="btn-sm btn-outline-danger" title="Odebrat roli správce?"
                        text="Člověk zůstane členem organizace." confirm="Odebrat">Odebrat roli</x-confirm-button>
                </div>
            @empty
                <p class="text-body-secondary">Organizace zatím nemá správce.</p>
            @endforelse

            <form wire:submit="addAdmin" class="row g-2 mt-2" novalidate>
                <div class="col-md">
                    <input type="text" class="form-control form-control-sm @error('adminName') is-invalid @enderror" wire:model="adminName" placeholder="Jméno (u nového účtu)" aria-label="Jméno správce">
                    @error('adminName') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
                <div class="col-md">
                    <input type="email" class="form-control form-control-sm @error('adminEmail') is-invalid @enderror" wire:model="adminEmail" placeholder="E-mail" aria-label="E-mail správce">
                    @error('adminEmail') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-sm btn-outline-primary" wire:loading.attr="disabled" wire:target="addAdmin">Přidat správce</button>
                </div>
            </form>
        </div>
    </div>

    @unless ($isProtected)
        <div class="card border-danger-subtle">
            <div class="card-body">
                <h2 class="h6 mb-2">Stav organizace</h2>
                <p class="small text-body-secondary">Žádná změna nemaže data. Při zastavení se rozpracovaná obsluha ukončí a přivolání zruší.
                    Pozastavení ponechá čekající lístky, archivace běhy uzavře.</p>
                <div class="d-flex flex-wrap gap-2">
                    @if ($organization->status !== \App\Enums\OrganizationStatus::Active)
                        <button type="button" class="btn btn-sm btn-outline-success" wire:click="activate">Aktivovat</button>
                    @endif
                    @if ($organization->status === \App\Enums\OrganizationStatus::Active)
                        <x-reason-button method="suspend" class="btn-sm btn-outline-warning" title="Pozastavit organizaci?"
                            text="Členové ztratí přístup a návštěvníci nebudou moci vstupovat." :reasons="['Konec pilotního provozu', 'Žádost organizace', 'Bezpečnostní důvod', 'Technická údržba']" confirm="Pozastavit">Pozastavit</x-reason-button>
                    @endif
                    @if ($organization->status !== \App\Enums\OrganizationStatus::Archived)
                        <x-reason-button method="archive" class="btn-sm btn-outline-danger" title="Archivovat organizaci?"
                            text="Všechny provozní běhy se uzavřou a čekající lístky zruší. Data zůstanou." :reasons="['Konec pilotního provozu', 'Žádost organizace', 'Vytvořeno omylem']" confirm="Archivovat">Archivovat</x-reason-button>
                    @endif
                </div>
            </div>
        </div>
    @endunless
</div>
