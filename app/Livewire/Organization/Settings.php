<?php

namespace App\Livewire\Organization;

use App\Actions\Organizations\OrganizationAdministration;
use App\Livewire\Concerns\EditsOrganizationProfile;
use App\Livewire\Concerns\Notifies;
use App\Models\Organization;
use App\Support\Tenancy\Tenancy;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Settings extends Component
{
    use EditsOrganizationProfile, Notifies;

    #[Locked]
    public ?int $organizationId = null;

    public function mount(Tenancy $tenancy): void
    {
        $this->organizationId = $tenancy->current()?->id;
        $this->fillProfile($this->organization());
    }

    public function save(OrganizationAdministration $administration): void
    {
        $organization = $this->organization();
        $attributes = $this->validatedProfile();

        $this->attempt(function () use ($organization, $attributes, $administration): void {
            $administration->update($organization, $attributes, auth()->user());
            $this->storeLogo($organization, $administration);
        }, 'Nastavení bylo uloženo.');
    }

    public function removeLogo(OrganizationAdministration $administration): void
    {
        $organization = $this->organization();

        $this->attempt(fn () => $administration->removeLogo($organization, auth()->user()), 'Logo bylo odstraněno.');
    }

    private function organization(): Organization
    {
        $organization = Organization::query()->find($this->organizationId);
        abort_if($organization === null, 403);
        $this->authorize('manage', $organization);

        return $organization;
    }

    public function render(): View
    {
        $organization = $this->organization();

        return view('livewire.organization.settings', [
            'organization' => $organization,
            'hasLogo' => $organization->logo()->exists(),
            'timezones' => timezone_identifiers_list(),
        ]);
    }
}
