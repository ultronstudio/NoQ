<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Everything inside one organization. Creating organizations and changing
 * their status belongs to the platform (the "platform" gate), not here.
 */
class OrganizationPolicy
{
    public function view(User $user, Organization $organization): Response
    {
        return $user->canAccessOrganization($organization->id) ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * Members, settings and audit records of the organization.
     */
    public function manage(User $user, Organization $organization): Response
    {
        if (! $user->canAccessOrganization($organization->id)) {
            return Response::denyAsNotFound();
        }

        return $user->administersOrganization($organization->id) ? Response::allow() : Response::deny();
    }
}
