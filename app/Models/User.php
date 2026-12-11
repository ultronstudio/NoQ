<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\AccountLinkPurpose;
use App\Enums\AccountMailStatus;
use App\Enums\OrganizationRole;
use App\Enums\Role;
use App\Notifications\AccountLinkNotification;
use App\Support\Tenancy\Tenancy;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property bool $is_super_admin
 * @property Carbon|null $deactivated_at
 * @property bool $must_change_password
 * @property bool $activation_pending
 * @property bool $password_reset_required
 * @property bool $account_link_handed_over
 * @property AccountMailStatus|null $account_mail_status
 * @property Carbon|null $account_mail_at
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'deactivated_at' => 'datetime',
            'must_change_password' => 'boolean',
            'activation_pending' => 'boolean',
            'password_reset_required' => 'boolean',
            'account_link_handed_over' => 'boolean',
            'account_mail_status' => AccountMailStatus::class,
            'account_mail_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->deactivated_at === null;
    }

    /**
     * Not deactivated, activated by invitation and not waiting for a forced reset.
     */
    public function canSignIn(): bool
    {
        return $this->isActive() && ! $this->activation_pending && ! $this->password_reset_required;
    }

    /**
     * Should anything use Laravel's broker directly, the link is still built
     * from APP_URL and sent with the NoQ template.
     */
    public function sendPasswordResetNotification(#[SensitiveParameter] $token): void
    {
        $url = rtrim(config()->string('app.url'), '/')
            .route(AccountLinkPurpose::PasswordReset->openRoute(), ['userId' => $this->id, 'token' => $token], absolute: false);

        $this->notifyNow(new AccountLinkNotification(AccountLinkPurpose::PasswordReset, $url));
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }

    /**
     * @return HasMany<VirtualQueue, $this>
     */
    public function virtualQueues(): HasMany
    {
        return $this->hasMany(VirtualQueue::class);
    }

    /**
     * @return HasMany<QueueSession, $this>
     */
    public function openedQueueSessions(): HasMany
    {
        return $this->hasMany(QueueSession::class, 'opened_by_user_id');
    }

    /**
     * @return HasMany<QueueSession, $this>
     */
    public function closedQueueSessions(): HasMany
    {
        return $this->hasMany(QueueSession::class, 'closed_by_user_id');
    }

    /**
     * @return HasMany<QueueEntryStatusChange, $this>
     */
    public function queueEntryStatusChanges(): HasMany
    {
        return $this->hasMany(QueueEntryStatusChange::class, 'changed_by_user_id');
    }

    /**
     * @return HasMany<RoleAssignment, $this>
     */
    public function roleAssignments(): HasMany
    {
        return $this->hasMany(RoleAssignment::class);
    }

    /**
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * @param  Builder<User>  $query
     */
    #[Scope]
    protected function memberOf(Builder $query, int $organizationId): void
    {
        $query->whereHas('memberships', fn ($memberships) => $memberships->where('organization_id', $organizationId));
    }

    public function organizationRole(int $organizationId): ?OrganizationRole
    {
        return app(Tenancy::class)->roleOf($this, $organizationId);
    }

    public function canAccessOrganization(int $organizationId): bool
    {
        return $this->organizationRole($organizationId) !== null;
    }

    public function administersOrganization(int $organizationId): bool
    {
        return $this->organizationRole($organizationId) === OrganizationRole::Admin;
    }

    /**
     * Admins of the queue's organization and the queue's creator have full
     * operator access to it; QueueSupervisor is the delegated equivalent for
     * anyone else. Nothing counts without access to the organization, so a
     * leftover ownership or role never reaches across organizations.
     */
    public function isSupervisorOf(VirtualQueue $virtualQueue): bool
    {
        $role = $this->organizationRole($virtualQueue->organization_id);

        if ($role === null) {
            return false;
        }

        return $role === OrganizationRole::Admin
            || $virtualQueue->user_id === $this->id
            || $this->roleAssignments()
                ->where('role', Role::QueueSupervisor)
                ->where('virtual_queue_id', $virtualQueue->id)
                ->exists();
    }

    /**
     * Service point ids this user may call entries to / resolve entries at
     * within the given queue: every service point if they supervise the
     * queue, otherwise only the ones they are explicitly assigned to work.
     *
     * @return list<int>
     */
    public function operableServicePointIdsFor(VirtualQueue $virtualQueue): array
    {
        if ($this->isSupervisorOf($virtualQueue)) {
            return array_values($virtualQueue->servicePoints()->whereNull('archived_at')->pluck('id')->map(fn ($id) => (int) $id)->all());
        }

        if (! $this->canAccessOrganization($virtualQueue->organization_id)) {
            return [];
        }

        return array_values($this->roleAssignments()
            ->where('role', Role::ServicePointWorker)
            ->whereHas('servicePoint', fn ($query) => $query->where('virtual_queue_id', $virtualQueue->id))
            ->pluck('service_point_id')
            ->map(fn ($id) => (int) $id)
            ->all());
    }

    public function canViewQueue(VirtualQueue $virtualQueue): bool
    {
        // Any assignment counts, so a worker keeps read access while their point is archived.
        return $this->isSupervisorOf($virtualQueue)
            || ($this->canAccessOrganization($virtualQueue->organization_id)
                && $this->roleAssignments()->where('virtual_queue_id', $virtualQueue->id)->exists());
    }

    public function canOperateServicePoint(ServicePoint $servicePoint): bool
    {
        return in_array($servicePoint->id, $this->operableServicePointIdsFor($servicePoint->virtualQueue), true);
    }

    /**
     * Whether the user may call/complete/cancel/no-show this specific
     * entry: supervisors may act on any entry in their queue, a service
     * point worker only on entries already assigned to their own point(s).
     */
    public function canManageEntry(QueueEntry $entry): bool
    {
        $virtualQueue = $entry->session->virtualQueue;

        if ($this->isSupervisorOf($virtualQueue)) {
            return true;
        }

        return $entry->service_point_id !== null
            && in_array($entry->service_point_id, $this->operableServicePointIdsFor($virtualQueue), true);
    }
}
