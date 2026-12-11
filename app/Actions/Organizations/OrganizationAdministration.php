<?php

namespace App\Actions\Organizations;

use App\Enums\AuditAction;
use App\Exceptions\UserAdministrationException;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\OrganizationLogo;
use App\Models\User;
use App\Support\DemoGuard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Founding and configuring organizations. Which fields a person may change is
 * decided by the caller (the platform or the organization's own settings).
 * Status changes are ChangeOrganizationStatus.
 */
final class OrganizationAdministration
{
    public function __construct(private readonly DemoGuard $demo) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes, User $actor): Organization
    {
        $this->demo->assertOrganizationAllowed();

        return DB::transaction(function () use ($attributes, $actor): Organization {
            $attributes['slug'] = ($attributes['slug'] ?? '') ?: $this->freeSlug((string) $attributes['name']);

            $organization = Organization::create($attributes);

            AuditLog::record($actor, AuditAction::OrganizationCreated, $organization->name, 'Nová organizace.', null);
            AuditLog::record($actor, AuditAction::OrganizationCreated, $organization->name, 'Nová organizace.', $organization->id);

            return $organization;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  bool  $byPlatform  Also recorded in the platform's own log.
     */
    public function update(Organization $organization, array $attributes, User $actor, bool $byPlatform = false): void
    {
        $this->demo->assertOrganizationChangeable($organization);

        DB::transaction(function () use ($organization, $attributes, $actor, $byPlatform): void {
            $organization->fill($attributes);

            if (! $organization->isDirty()) {
                return;
            }

            $changed = implode(', ', array_keys($organization->getDirty()));
            $organization->save();

            AuditLog::record($actor, AuditAction::OrganizationUpdated, $organization->name, "Změněno: {$changed}", $organization->id);

            if ($byPlatform) {
                AuditLog::record($actor, AuditAction::OrganizationUpdated, $organization->name, "Změněno: {$changed}", null);
            }
        });
    }

    /**
     * The file is validated by the caller as a small raster image.
     */
    public function setLogo(Organization $organization, UploadedFile $file, User $actor): void
    {
        $this->assertLogoAllowed($organization);

        OrganizationLogo::query()->updateOrCreate(
            ['organization_id' => $organization->id],
            ['mime' => (string) $file->getMimeType(), 'data' => base64_encode((string) $file->getContent())],
        );

        AuditLog::record($actor, AuditAction::OrganizationUpdated, $organization->name, 'Změněno: logo', $organization->id);
    }

    public function removeLogo(Organization $organization, User $actor): void
    {
        $this->assertLogoAllowed($organization);

        if (OrganizationLogo::query()->where('organization_id', $organization->id)->delete()) {
            AuditLog::record($actor, AuditAction::OrganizationUpdated, $organization->name, 'Odstraněno logo', $organization->id);
        }
    }

    private function assertLogoAllowed(Organization $organization): void
    {
        // Anybody can sign in to the demo; it must not host arbitrary pictures.
        if ($this->demo->active()) {
            throw new UserAdministrationException('V demu nelze nahrávat obrázky.');
        }
    }

    private function freeSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name), 50, '') ?: 'organizace';
        $slug = $base;

        for ($i = 2; Organization::query()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
