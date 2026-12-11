<?php

namespace App\Policies;

use App\Models\User;

/**
 * Gates the platform-wide account directory (/platform/users) and changes to
 * accounts themselves. Platform administrators only; organization admins manage
 * memberships, never accounts (see OrganizationPolicy). The invariants that
 * apply even to platform administrators live in
 * App\Actions\Users\UserAdministration.
 */
class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_super_admin;
    }

    public function manage(User $user): bool
    {
        return $user->is_super_admin;
    }
}
