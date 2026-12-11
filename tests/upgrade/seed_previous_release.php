<?php

/**
 * Rows as the single-organization release left them, written with plain
 * queries so they do not depend on today's models. Used by the SQLite upgrade
 * test and by tests/concurrency/run.php on the real database servers.
 *
 * @return list<string> Migrations of that release.
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

return function (): array {
    $previous = array_values(array_filter(
        glob(database_path('migrations/*.php')) ?: [],
        fn (string $path) => basename($path) < '2026_12_12',
    ));
    Artisan::call('migrate', ['--path' => $previous, '--realpath' => true, '--force' => true]);

    $now = now()->toDateTimeString();

    foreach ([
        [1, 'Super', 'super@example.test', true, null],
        [2, 'Vlastník', 'owner@example.test', false, null],
        [3, 'Bývalý', 'former@example.test', false, $now],
    ] as [$id, $name, $email, $super, $deactivated]) {
        DB::table('users')->insert([
            'id' => $id, 'name' => $name, 'email' => $email, 'password' => 'hash-'.$id,
            'is_super_admin' => $super, 'deactivated_at' => $deactivated, 'must_change_password' => $id === 2,
        ]);
    }

    DB::table('virtual_queues')->insert(['id' => 1, 'user_id' => 2, 'public_id' => str_repeat('A', 26), 'name' => 'Q']);
    DB::table('virtual_queues')->insert(['id' => 2, 'user_id' => 1, 'public_id' => str_repeat('B', 26), 'name' => 'Archivovaná', 'archived_at' => $now]);
    DB::table('queue_opening_hours')->insert(['virtual_queue_id' => 1, 'weekday' => 1, 'opens_at' => '08:00', 'closes_at' => '16:00']);
    DB::table('service_points')->insert(['id' => 1, 'virtual_queue_id' => 1, 'name' => 'P']);
    DB::table('queue_sessions')->insert(['id' => 1, 'virtual_queue_id' => 1, 'opened_by_user_id' => 2, 'status' => 'open', 'next_number' => 3, 'opened_at' => $now]);

    foreach ([1, 2] as $number) {
        DB::table('queue_entries')->insert(['id' => $number, 'queue_session_id' => 1, 'service_point_id' => 1, 'tracking_token_hash' => hash('sha256', "t{$number}"), 'number' => $number, 'status' => 'waiting']);
        DB::table('queue_entry_status_changes')->insert(['queue_entry_id' => $number, 'to_status' => 'waiting', 'actor' => 'visitor', 'service_point_id' => 1]);
    }

    DB::table('role_assignments')->insert(['user_id' => 3, 'role' => 'service_point_worker', 'virtual_queue_id' => 1, 'service_point_id' => 1]);

    foreach (['queue_archived', 'super_admin_revoked'] as $action) {
        DB::table('audit_logs')->insert(['user_id' => 1, 'actor_name' => 'Super', 'action' => $action, 'subject' => 's', 'reason' => 'r']);
    }

    return $previous;
};
