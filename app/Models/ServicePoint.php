<?php

namespace App\Models;

use App\Enums\Role;
use Database\Factories\ServicePointFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A single service desk/counter within a VirtualQueue (e.g. "Přepážka 1").
 * Inactive service points are kept for historical records rather than deleted.
 *
 * @property int $id
 * @property int $virtual_queue_id
 * @property string $name
 * @property int $sort_order
 * @property bool $is_active
 * @property string|null $location
 * @property Carbon|null $archived_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['virtual_queue_id', 'name', 'sort_order', 'is_active', 'location', 'archived_at'])]
class ServicePoint extends Model
{
    /** @use HasFactory<ServicePointFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'archived_at' => 'datetime',
        ];
    }

    /**
     * Points a visitor may be sent to: in service and with somebody there.
     *
     * @param  Builder<ServicePoint>  $query
     */
    #[Scope]
    protected function available(Builder $query): void
    {
        $query->where('service_points.is_active', true)
            ->whereNull('service_points.archived_at')
            ->whereHas('roleAssignments', fn ($assignments) => $assignments
                ->where('role', Role::ServicePointWorker)
                ->whereHas('user', fn ($user) => $user->whereNull('deactivated_at')->where('activation_pending', false)));
    }

    /**
     * @return BelongsTo<VirtualQueue, $this>
     */
    public function virtualQueue(): BelongsTo
    {
        return $this->belongsTo(VirtualQueue::class);
    }

    /**
     * @return HasMany<QueueEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(QueueEntry::class);
    }

    /**
     * @return HasMany<QueueEntryStatusChange, $this>
     */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(QueueEntryStatusChange::class);
    }

    /**
     * @return HasMany<RoleAssignment, $this>
     */
    public function roleAssignments(): HasMany
    {
        return $this->hasMany(RoleAssignment::class);
    }
}
