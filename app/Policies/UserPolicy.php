<?php

namespace App\Policies;

use App\Models\User;

/**
 * Gates the global user directory (/users) and account administration.
 * Only super admins; queue owners and supervisors get nothing here. The
 * invariants that apply even to super admins live in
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
