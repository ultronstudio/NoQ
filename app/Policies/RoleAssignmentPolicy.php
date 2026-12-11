<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Models\VirtualQueue;

/**
 * Who may delegate access to a VirtualQueue. A supervisor (organization
 * admin, creator or explicit QueueSupervisor) may deputize
 * ServicePointWorkers for their own queue, but only an admin of the queue's
 * organization may appoint another QueueSupervisor — otherwise a supervisor
 * could freely mint peers with their own full access.
 */
class RoleAssignmentPolicy
{
    public function create(User $user, VirtualQueue $virtualQueue, Role $role): bool
    {
        return match ($role) {
            Role::QueueSupervisor => $user->administersOrganization($virtualQueue->organization_id),
            Role::ServicePointWorker => $user->isSupervisorOf($virtualQueue),
        };
    }

    public function delete(User $user, RoleAssignment $roleAssignment): bool
    {
        return $this->create($user, $roleAssignment->virtualQueue, $roleAssignment->role);
    }
}
