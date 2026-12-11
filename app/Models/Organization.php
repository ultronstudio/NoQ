<?php

namespace App\Models;

use App\Enums\OrganizationStatus;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * An independent tenant. Organizations are never deleted, only archived.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string $slug
 * @property OrganizationStatus $status
 * @property string|null $contact_name
 * @property string|null $contact_email
 * @property string|null $contact_phone
 * @property string $timezone
 * @property string $locale
 * @property Carbon|null $pilot_ends_at
 * @property string|null $brand_color
 * @property array<string, mixed>|null $settings Reserved for optional features.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read int|null $memberships_count
 * @property-read int|null $virtual_queues_count
 * @property-read int|null $service_points_count
 */
#[Fillable(['name', 'slug', 'contact_name', 'contact_email', 'contact_phone', 'timezone', 'locale', 'pilot_ends_at', 'brand_color', 'settings'])]
class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'active',
        'timezone' => 'Europe/Prague',
        'locale' => 'cs',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $organization): void {
            $organization->public_id ??= (string) Str::ulid();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrganizationStatus::class,
            'pilot_ends_at' => 'datetime',
            'settings' => 'array',
        ];
    }

    /**
     * Whether members may work and visitors may join.
     */
    public function isOperational(): bool
    {
        return $this->status === OrganizationStatus::Active && ! $this->pilotHasEnded();
    }

    public function pilotHasEnded(): bool
    {
        return $this->pilot_ends_at !== null && $this->pilot_ends_at->isPast();
    }

    /**
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps();
    }

    /**
     * @return HasMany<VirtualQueue, $this>
     */
    public function virtualQueues(): HasMany
    {
        return $this->hasMany(VirtualQueue::class);
    }

    /**
     * @return HasOne<OrganizationLogo, $this>
     */
    public function logo(): HasOne
    {
        return $this->hasOne(OrganizationLogo::class);
    }
}
