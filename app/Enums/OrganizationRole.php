<?php

namespace App\Enums;

/**
 * What a member may do in one organization. Platform administration is not a
 * role here: it is users.is_super_admin.
 */
enum OrganizationRole: string
{
    case Admin = 'admin';
    case Member = 'member';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Správce organizace',
            self::Member => 'Člen',
        };
    }
}
