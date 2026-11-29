<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InstallationState
{
    public function isCompleted(): bool
    {
        if (Schema::hasTable('installation_state')
            && DB::table('installation_state')->where('id', 1)->whereNotNull('completed_at')->exists()) {
            return true;
        }

        // An existing super admin also prevents first setup, even on legacy installations.
        return Schema::hasColumn('users', 'is_super_admin')
            && User::query()->where('is_super_admin', true)->exists();
    }
}
