<?php

namespace App\Support\Demo;

use App\Enums\Instance;
use App\Enums\OrganizationRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Restores the demo instance to its initial state.
 *
 * It only ever deletes rows (never drops a database or a table) and refuses
 * unless every independent condition holds: the instance is "demo", resetting
 * is explicitly enabled, the database was claimed for the demo while empty,
 * no deployment is in progress and no other reset is running.
 */
final class DemoReset
{
    /** Children before parents, so foreign keys hold at every step. */
    private const array TABLES = [
        'queue_entry_status_changes', 'queue_entries', 'queue_sessions', 'role_assignments',
        'service_points', 'queue_opening_hours', 'virtual_queues', 'audit_logs', 'sessions',
        'password_reset_tokens', 'invitation_tokens', 'jobs', 'job_batches', 'failed_jobs',
        'organization_user', 'organization_logos', 'organizations', 'users',
    ];

    public function __construct(private readonly SampleData $sampleData) {}

    /**
     * Claims an empty database for the demo and fills it.
     */
    public function initialize(): void
    {
        $this->assertConfigured();

        if (User::query()->exists() || Organization::query()->exists()) {
            throw new RuntimeException('Databáze není prázdná. Demonstrační databázi lze založit jen nad prázdnou databází.');
        }

        DB::table('installation_state')->where('id', 1)->update(['is_demo_database' => true]);

        $this->run();
    }

    public function isDue(): bool
    {
        $last = DB::table('installation_state')->where('id', 1)->value('demo_reset_at');

        return $last === null || now()->parse($last)->addHours(config()->integer('noq.demo.reset_hours')) <= now();
    }

    public function run(): void
    {
        $this->assertConfigured();
        $this->assertDemoDatabase();
        $this->assertNoDeploymentInProgress();

        $lock = Cache::lock('noq:demo-reset', 600);

        if (! $lock->get()) {
            throw new RuntimeException('Jiný reset právě probíhá.');
        }

        try {
            // One transaction: visitors see either the old state or the new one.
            DB::transaction(function (): void {
                foreach (self::TABLES as $table) {
                    if (Schema::hasTable($table)) {
                        DB::table($table)->delete();
                    }
                }

                $this->seed();

                DB::table('installation_state')->where('id', 1)->update([
                    'completed_at' => now(),
                    'demo_reset_at' => now(),
                ]);
            });
        } finally {
            $lock->release();
        }
    }

    private function seed(): void
    {
        $users = [];
        $organization = Organization::create(['name' => 'Demo organizace', 'slug' => DemoAccounts::ORGANIZATION_SLUG]);

        foreach (DemoAccounts::ALL as $key => $account) {
            $user = new User;
            $user->forceFill([
                'name' => $account['name'],
                'email' => $account['email'],
                'password' => config()->string('noq.demo.password'),
                'is_super_admin' => $account['super_admin'],
            ])->save();
            $users[$key] = $user;

            Membership::create([
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'role' => $account['super_admin'] ? OrganizationRole::Admin : OrganizationRole::Member,
            ]);
        }

        $this->sampleData->create($organization, $users['owner'], $users['supervisor'], $users['worker']);
    }

    private function assertConfigured(): void
    {
        if (Instance::configured() !== Instance::Demo) {
            throw new RuntimeException('Reset je povolen pouze s NOQ_INSTANCE=demo.');
        }

        if (strlen((string) config('noq.demo.password')) < 8) {
            throw new RuntimeException('Nastavte NOQ_DEMO_PASSWORD (alespoň 8 znaků).');
        }

        if (config('noq.demo.reset_enabled') !== true) {
            throw new RuntimeException('Reset není povolen (NOQ_DEMO_RESET_ENABLED=true).');
        }
    }

    private function assertDemoDatabase(): void
    {
        $isDemo = Schema::hasColumn('installation_state', 'is_demo_database')
            && DB::table('installation_state')->where('id', 1)->where('is_demo_database', true)->exists();

        if (! $isDemo) {
            throw new RuntimeException('Tato databáze není označená jako demonstrační (spusťte noq:demo-reset --initialize nad prázdnou databází).');
        }
    }

    private function assertNoDeploymentInProgress(): void
    {
        if (app()->isDownForMaintenance()) {
            throw new RuntimeException('Aplikace je v režimu údržby.');
        }

        /** @var Migrator $migrator */
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]);

        if (array_diff(array_keys($files), $migrator->getRepository()->getRan()) !== []) {
            throw new RuntimeException('Existují neprovedené migrace.');
        }
    }
}
