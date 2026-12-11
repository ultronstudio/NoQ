<div class="card">
    <div class="card-body">
        <form wire:submit="save" novalidate>
            <x-organization-fields :timezones="$timezones" :has-logo="$hasLogo" :organization="$organization" />
            <button type="submit" class="btn btn-primary mt-3" wire:loading.attr="disabled" wire:target="save, logo">Uložit</button>
        </form>
    </div>
</div>
