<?php

namespace App\Models;

use App\Enums\NumberResetRule;
use App\Enums\QueueOperationMode;
use App\Enums\QueueSessionStatus;
use App\Enums\ServiceStrategy;
use App\Support\Queue\QueueSchedule;
use Carbon\CarbonInterface;
use Database\Factories\VirtualQueueFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LogicException;

/**
 * A long-lived definition of a queue (e.g. "Studijní oddělení").
 * Actual operation happens in its QueueSession records.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $user_id
 * @property string $public_id
 * @property string $name
 * @property string|null $description
 * @property int|null $max_waiting
 * @property Carbon|null $archived_at
 * @property QueueOperationMode $operation_mode
 * @property string $timezone
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property bool $auto_session
 * @property int $start_number
 * @property NumberResetRule $number_reset
 * @property string|null $ticket_prefix
 * @property ServiceStrategy $service_strategy
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'organization_id', 'user_id', 'name', 'description', 'max_waiting', 'operation_mode', 'timezone', 'starts_at', 'ends_at',
    'auto_session', 'start_number', 'number_reset', 'ticket_prefix', 'service_strategy',
])]
class VirtualQueue extends Model
{
    /** @use HasFactory<VirtualQueueFactory> */
    use HasFactory;

    /**
     * Mirrors the column defaults so a freshly created model behaves the
     * same as one read back from the database.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'operation_mode' => 'recurring',
        'timezone' => 'Europe/Prague',
        'auto_session' => false,
        'start_number' => 1,
        'number_reset' => 'per_session',
        'service_strategy' => 'fifo',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $virtualQueue): void {
            $virtualQueue->public_id ??= (string) Str::ulid();
        });

        // A queue never moves: its history and staff belong to one organization.
        static::updating(function (self $virtualQueue): void {
            if ($virtualQueue->isDirty('organization_id')) {
                throw new LogicException('A queue cannot be moved to another organization.');
            }
        });
    }

    /**
     * Queues of one organization. Without an organization there are none.
     *
     * @param  Builder<VirtualQueue>  $query
     */
    #[Scope]
    protected function inOrganization(Builder $query, ?int $organizationId): void
    {
        $organizationId === null
            ? $query->whereRaw('1 = 0')
            : $query->where('virtual_queues.organization_id', $organizationId);
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'max_waiting' => 'integer',
            'archived_at' => 'datetime',
            'operation_mode' => QueueOperationMode::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'auto_session' => 'boolean',
            'start_number' => 'integer',
            'number_reset' => NumberResetRule::class,
            'service_strategy' => ServiceStrategy::class,
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<QueueSession, $this>
     */
    public function sessions(): HasMany
    {
        return $this->hasMany(QueueSession::class);
    }

    /**
     * @return HasMany<ServicePoint, $this>
     */
    public function servicePoints(): HasMany
    {
        return $this->hasMany(ServicePoint::class);
    }

    /**
     * The single session currently open or paused for this queue, if any.
     *
     * @return HasOne<QueueSession, $this>
     */
    public function activeSession(): HasOne
    {
        return $this->hasOne(QueueSession::class)
            ->whereIn('status', [QueueSessionStatus::Open, QueueSessionStatus::Paused]);
    }

    /**
     * @return HasMany<RoleAssignment, $this>
     */
    public function roleAssignments(): HasMany
    {
        return $this->hasMany(RoleAssignment::class);
    }

    /**
     * @return HasMany<QueueOpeningHour, $this>
     */
    public function openingHours(): HasMany
    {
        return $this->hasMany(QueueOpeningHour::class)->orderBy('weekday');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function schedule(): QueueSchedule
    {
        return new QueueSchedule($this);
    }

    /**
     * Timestamps are stored in UTC; people read them in the queue's timezone.
     */
    public function localTime(?CarbonInterface $moment): string
    {
        return $moment === null ? '' : $moment->toImmutable()->setTimezone($this->timezone)->format('j. n. Y H:i');
    }
}
