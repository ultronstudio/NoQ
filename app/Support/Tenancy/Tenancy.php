<?php

namespace App\Support\Tenancy;

use App\Enums\OrganizationRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The one place that decides which organization a request works in and what
 * the signed-in person may do there. Everything is re-checked against the
 * database on every call; the session only remembers a preference.
 *
 * Fail closed: without a valid organization there is no data, never all data.
 */
final class Tenancy
{
    private const string CURRENT = 'noq.organization';

    private const string SUPPORT = 'noq.support_organization';

    /**
     * The user's role in the organization right now, or null for no access.
     * Suspended, archived and expired organizations give members no access.
     */
    public function roleOf(User $user, int $organizationId): ?OrganizationRole
    {
        if ($this->supportOrganizationId($user) === $organizationId) {
            return OrganizationRole::Admin;
        }

        $membership = Membership::query()
            ->where('organization_id', $organizationId)
            ->where('user_id', $user->id)
            ->with('organization')
            ->first();

        return $membership?->organization?->isOperational() ? $membership->role : null;
    }

    /**
     * The organization a platform administrator has openly entered.
     */
    public function supportOrganizationId(User $user): ?int
    {
        // Only ever the signed-in administrator's own, visible choice.
        if (! $user->is_super_admin || auth()->id() !== $user->id) {
            return null;
        }

        $id = session(self::SUPPORT);

        return is_int($id) ? $id : null;
    }

    public function current(): ?Organization
    {
        $user = auth()->user();

        if ($user === null) {
            return null;
        }

        $support = $this->supportOrganizationId($user);

        if ($support !== null) {
            return Organization::query()->find($support);
        }

        $available = $this->organizationsOf($user);
        $preferred = session(self::CURRENT);

        return $available->firstWhere('id', $preferred) ?? $available->first();
    }

    /**
     * Organizations the user can work in as a member.
     *
     * @return Collection<int, Organization>
     */
    public function organizationsOf(User $user): Collection
    {
        return Organization::query()
            ->whereHas('memberships', fn ($query) => $query->where('user_id', $user->id))
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->filter(fn (Organization $organization) => $organization->isOperational())
            ->values()
            ->toBase();
    }

    /**
     * Switches the preferred organization; ignored unless the user belongs to it.
     */
    public function select(User $user, Organization $organization): bool
    {
        if (! $this->organizationsOf($user)->contains('id', $organization->id)) {
            return false;
        }

        session([self::CURRENT => $organization->id]);

        return true;
    }

    public function enterSupport(User $user, Organization $organization): void
    {
        abort_unless($user->is_super_admin, 403);

        session([self::SUPPORT => $organization->id]);
    }

    public function leaveSupport(): void
    {
        session()->forget(self::SUPPORT);
    }
}
