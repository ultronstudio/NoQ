<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\User;
use App\Models\VirtualQueue;
use App\Support\Tenancy\Tenancy;
use Illuminate\Auth\Access\Response;

/**
 * Ownership plus role-based authorization, always inside one organization.
 * Full access ("update") is granted to the organization's admins, the queue's
 * creator and its QueueSupervisor(s). "view" is broader: it also covers
 * ServicePointWorker assignments, since workers need to open the queue page to
 * serve their own counter. See App\Models\User and docs/domain-model.md.
 *
 * A queue of an organization the user cannot access answers "not found".
 */
class VirtualQueuePolicy
{
    public function view(User $user, VirtualQueue $virtualQueue): Response
    {
        return $this->within($user, $virtualQueue, fn () => $user->canViewQueue($virtualQueue));
    }

    public function create(User $user, ?Organization $organization = null): bool
    {
        // Without a specific organization: whether there is any the user may create in.
        return $organization === null
            ? app(Tenancy::class)->organizationsOf($user)->isNotEmpty()
            : $user->canAccessOrganization($organization->id);
    }

    public function update(User $user, VirtualQueue $virtualQueue): Response
    {
        return $this->within($user, $virtualQueue, fn () => $user->isSupervisorOf($virtualQueue));
    }

    public function delete(User $user, VirtualQueue $virtualQueue): Response
    {
        return $this->within($user, $virtualQueue, fn () => $user->administersOrganization($virtualQueue->organization_id)
            || $virtualQueue->user_id === $user->id);
    }

    /**
     * @param  callable(): bool  $allowed
     */
    private function within(User $user, VirtualQueue $virtualQueue, callable $allowed): Response
    {
        if (! $user->canAccessOrganization($virtualQueue->organization_id)) {
            return Response::denyAsNotFound();
        }

        return $allowed() ? Response::allow() : Response::deny();
    }
}
