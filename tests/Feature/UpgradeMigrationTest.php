<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Upgrades a database created by the previous release, with data in it, and
 * checks nothing is lost. Uses its own file database: SQLite rebuilds
 * queue_sessions here, which must not cascade into the tickets.
 */
class UpgradeMigrationTest extends TestCase
{
    private string $file;

    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = tempnam(sys_get_temp_dir(), 'noq-upgrade-');
        $this->originalConnection = config('database.default');

        config([
            'database.connections.upgrade' => ['driver' => 'sqlite', 'database' => $this->file, 'foreign_key_constraints' => true],
            'database.default' => 'upgrade',
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge('upgrade');
        config(['database.default' => $this->originalConnection]);
        @unlink($this->file);

        parent::tearDown();
    }

    public function test_accounts_with_a_temporary_password_keep_their_access(): void
    {
        $previous = array_filter(
            glob(database_path('migrations/*.php')) ?: [],
            fn (string $path) => basename($path) < '2026_12_11',
        );
        Artisan::call('migrate', ['--path' => array_values($previous), '--realpath' => true, '--force' => true]);

        $hash = Hash::make('docasne-heslo');
        DB::table('users')->insert(['id' => 1, 'name' => 'A', 'email' => 'a@example.test', 'password' => $hash, 'must_change_password' => true]);

        Artisan::call('migrate', ['--force' => true]);

        $user = User::query()->findOrFail(1);
        $this->assertSame($hash, $user->password);
        $this->assertTrue($user->must_change_password);
        $this->assertTrue($user->canSignIn());
        $this->assertTrue(Auth::validate(['email' => 'a@example.test', 'password' => 'docasne-heslo']));
    }

    public function test_a_single_organization_installation_becomes_the_default_organization(): void
    {
        (require base_path('tests/upgrade/seed_previous_release.php'))();

        Artisan::call('migrate', ['--force' => true]);

        $this->assertSame([], (require base_path('tests/upgrade/verify_organizations.php'))());
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        $this->assertSame(1, DB::select('PRAGMA foreign_keys')[0]->foreign_keys);
        $this->assertTrue(User::query()->findOrFail(1)->administersOrganization((int) DB::table('organizations')->value('id')));
    }

    public function test_a_fresh_installation_starts_without_an_organization(): void
    {
        Artisan::call('migrate', ['--force' => true]);

        $this->assertSame(0, DB::table('organizations')->count());
    }

    public function test_existing_queues_runs_and_tickets_survive_the_upgrade(): void
    {
        $previous = array_filter(
            glob(database_path('migrations/*.php')) ?: [],
            fn (string $path) => ! str_starts_with(basename($path), '2026_12_'),
        );
        Artisan::call('migrate', ['--path' => array_values($previous), '--realpath' => true, '--force' => true]);

        DB::table('users')->insert(['id' => 1, 'name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'is_super_admin' => true]);
        DB::table('virtual_queues')->insert(['id' => 1, 'user_id' => 1, 'public_id' => str_repeat('A', 26), 'name' => 'Q']);
        DB::table('queue_sessions')->insert(['id' => 1, 'virtual_queue_id' => 1, 'opened_by_user_id' => 1, 'status' => 'open', 'next_number' => 3, 'opened_at' => now()]);
        DB::table('service_points')->insert(['id' => 1, 'virtual_queue_id' => 1, 'name' => 'P']);

        foreach ([1, 2] as $number) {
            DB::table('queue_entries')->insert(['id' => $number, 'queue_session_id' => 1, 'service_point_id' => 1, 'tracking_token_hash' => hash('sha256', "t{$number}"), 'number' => $number, 'status' => 'waiting']);
            DB::table('queue_entry_status_changes')->insert(['queue_entry_id' => $number, 'to_status' => 'waiting', 'actor' => 'visitor', 'service_point_id' => 1]);
        }

        Artisan::call('migrate', ['--force' => true]);

        $this->assertSame(2, DB::table('queue_entries')->count());
        $this->assertSame(2, DB::table('queue_entry_status_changes')->count());
        $this->assertSame(1, (int) DB::table('queue_entries')->where('id', 1)->value('service_point_id'));
        $this->assertSame(1, (int) DB::table('queue_sessions')->value('opened_by_user_id'));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        $this->assertSame(1, DB::select('PRAGMA foreign_keys')[0]->foreign_keys);

        // Defaults keep the previous behaviour.
        $queue = DB::table('virtual_queues')->first();
        $this->assertSame(['recurring', 'fifo', 'per_session', 1], [$queue->operation_mode, $queue->service_strategy, $queue->number_reset, (int) $queue->start_number]);
        $this->assertNull(DB::table('users')->value('deactivated_at'));
    }
}
