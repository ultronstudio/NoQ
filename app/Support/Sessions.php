<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class Sessions
{
    /**
     * Signs the account out everywhere. Drivers other than "database" are
     * covered by the AuthenticateSession and EnsureAccountIsActive middleware.
     */
    public static function end(User $user): void
    {
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config()->string('session.table'))
                ->where('user_id', $user->id)
                ->delete();
        }
    }
}
