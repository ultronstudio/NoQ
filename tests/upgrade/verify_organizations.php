<?php

/**
 * What must be true after upgrading the data of seed_previous_release.php.
 *
 * @return list<string> Broken expectations; empty when everything survived.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

return function (): array {
    $problems = [];
    $expect = function (bool $condition, string $what) use (&$problems): void {
        if (! $condition) {
            $problems[] = $what;
        }
    };

    $organization = DB::table('organizations')->get();
    $expect($organization->count() === 1 && $organization[0]->slug === 'default' && $organization[0]->status === 'active', 'one default organization');
    $id = $organization[0]->id ?? 0;

    $roles = DB::table('organization_user')->where('organization_id', $id)->orderBy('user_id')->pluck('role', 'user_id')->all();
    $expect($roles === [1 => 'admin', 2 => 'member', 3 => 'member'], 'every account is a member, super admins administer');

    $users = DB::table('users')->orderBy('id')->get();
    $expect($users->pluck('password')->all() === ['hash-1', 'hash-2', 'hash-3'], 'passwords unchanged');
    $expect((bool) $users[0]->is_super_admin && (bool) $users[1]->must_change_password && $users[2]->deactivated_at !== null, 'account flags unchanged');

    $expect(DB::table('virtual_queues')->where('organization_id', $id)->count() === 2, 'queues adopted, archived ones too');
    $expect(DB::table('virtual_queues')->orderBy('id')->pluck('public_id')->all() === [str_repeat('A', 26), str_repeat('B', 26)], 'public links unchanged');

    foreach (['queue_sessions' => 1, 'queue_entries' => 2, 'queue_entry_status_changes' => 2, 'service_points' => 1, 'role_assignments' => 1, 'queue_opening_hours' => 1] as $table => $count) {
        $expect(DB::table($table)->count() === $count, "{$table} survived");
    }

    $expect(DB::table('audit_logs')->where('action', 'queue_archived')->value('organization_id') == $id, 'audit records adopted');
    $expect(DB::table('audit_logs')->where('action', 'super_admin_revoked')->where('is_platform', true)->whereNull('organization_id')->exists(), 'platform events stay platform events');

    try {
        DB::table('virtual_queues')->insert(['user_id' => 1, 'public_id' => str_repeat('C', 26), 'name' => 'x']);
        $problems[] = 'a queue without an organization was accepted';
    } catch (QueryException) {
    }

    try {
        DB::table('virtual_queues')->insert(['organization_id' => 999, 'user_id' => 1, 'public_id' => str_repeat('D', 26), 'name' => 'x']);
        $problems[] = 'a queue of a missing organization was accepted';
    } catch (QueryException) {
    }

    return $problems;
};
