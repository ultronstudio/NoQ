{{-- Shared by the platform's and the organization's own settings form. --}}
@props(['timezones', 'hasLogo', 'organization'])

<div class="row g-3">
    <div class="col-md-6">
        <label for="org-name" class="form-label">Název</label>
        <input type="text" id="org-name" class="form-control @error('name') is-invalid @enderror" wire:model="name" maxlength="120">
        @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-6">
        <label for="org-timezone" class="form-label">Časové pásmo</label>
        <select id="org-timezone" class="form-select @error('timezone') is-invalid @enderror" wire:model="timezone">
            @foreach ($timezones as $zone)
                <option value="{{ $zone }}">{{ $zone }}</option>
            @endforeach
        </select>
        @error('timezone') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-4">
        <label for="org-contact-name" class="form-label">Kontaktní osoba</label>
        <input type="text" id="org-contact-name" class="form-control @error('contactName') is-invalid @enderror" wire:model="contactName">
        @error('contactName') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-4">
        <label for="org-contact-email" class="form-label">Kontaktní e-mail</label>
        <input type="email" id="org-contact-email" class="form-control @error('contactEmail') is-invalid @enderror" wire:model="contactEmail">
        @error('contactEmail') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-4">
        <label for="org-contact-phone" class="form-label">Telefon</label>
        <input type="text" id="org-contact-phone" class="form-control @error('contactPhone') is-invalid @enderror" wire:model="contactPhone">
        @error('contactPhone') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-4">
        <label for="org-color" class="form-label">Barva na veřejné stránce</label>
        <input type="text" id="org-color" class="form-control @error('brandColor') is-invalid @enderror" wire:model="brandColor" placeholder="#00b7ef" maxlength="7">
        @error('brandColor') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-8">
        <label for="org-logo" class="form-label">Logo (PNG, JPEG nebo WebP do 200 kB)</label>
        <input type="file" id="org-logo" class="form-control @error('logo') is-invalid @enderror" wire:model="logo" accept="image/png,image/jpeg,image/webp">
        @error('logo') <div class="invalid-feedback">{{ $message }}</div> @enderror
        @if ($hasLogo)
            <div class="d-flex align-items-center gap-3 mt-2">
                <img src="{{ route('organization.logo', $organization) }}?v={{ $organization->logo?->updated_at?->timestamp }}" alt="Současné logo" height="40">
                <button type="button" class="btn btn-sm btn-outline-danger" wire:click="removeLogo">Odstranit logo</button>
            </div>
        @endif
    </div>
</div>
