<?php

namespace App\Livewire\Concerns;

use App\Actions\Organizations\OrganizationAdministration;
use App\Models\Organization;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * The settings both the platform and an organization's own admins may change:
 * name, contacts, time zone and branding. Slug, status and the pilot period
 * are not here on purpose.
 */
trait EditsOrganizationProfile
{
    use WithFileUploads;

    public string $name = '';

    public string $contactName = '';

    public string $contactEmail = '';

    public string $contactPhone = '';

    public string $timezone = '';

    public string $brandColor = '';

    /** @var TemporaryUploadedFile|null */
    public $logo = null;

    protected function fillProfile(Organization $organization): void
    {
        $this->name = $organization->name;
        $this->contactName = $organization->contact_name ?? '';
        $this->contactEmail = $organization->contact_email ?? '';
        $this->contactPhone = $organization->contact_phone ?? '';
        $this->timezone = $organization->timezone;
        $this->brandColor = $organization->brand_color ?? '';
    }

    /**
     * @return array<string, mixed>
     */
    protected function validatedProfile(): array
    {
        $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'contactName' => ['nullable', 'string', 'max:120'],
            'contactEmail' => ['nullable', 'email', 'max:255'],
            'contactPhone' => ['nullable', 'string', 'max:40'],
            'timezone' => ['required', 'timezone:all'],
            'brandColor' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            // No SVG: it can carry scripts.
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:200', 'dimensions:max_width=2000,max_height=2000'],
        ], [
            'name.required' => 'Zadejte název organizace.',
            'brandColor.regex' => 'Barvu zadejte ve tvaru #00b7ef.',
            'logo.image' => 'Logo musí být obrázek.',
            'logo.mimes' => 'Logo musí být ve formátu PNG, JPEG nebo WebP.',
            'logo.max' => 'Logo smí mít nejvýše 200 kB.',
            'logo.dimensions' => 'Logo smí mít nejvýše 2000 × 2000 bodů.',
        ]);

        return [
            'name' => trim($this->name),
            'contact_name' => trim($this->contactName) ?: null,
            'contact_email' => trim($this->contactEmail) ?: null,
            'contact_phone' => trim($this->contactPhone) ?: null,
            'timezone' => $this->timezone,
            'brand_color' => $this->brandColor ?: null,
        ];
    }

    protected function storeLogo(Organization $organization, OrganizationAdministration $administration): void
    {
        if ($this->logo !== null) {
            $administration->setLogo($organization, $this->logo, auth()->user());
            $this->reset('logo');
        }
    }
}
