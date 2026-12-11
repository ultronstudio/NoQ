<?php

namespace Tests\Feature\Tenancy;

use App\Actions\Queue\JoinQueue;
use App\Actions\Queue\OpenQueueSession;
use App\Enums\OrganizationRole;
use App\Enums\Role;
use App\Models\Organization;
use App\Models\QueueSession;
use App\Models\RoleAssignment;
use App\Models\ServicePoint;
use App\Models\User;
use App\Models\VirtualQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two independent organizations, each with an admin, a queue owner, a worker,
 * a queue with a counter, a running session and a waiting ticket.
 */
abstract class TenancyTestCase extends TestCase
{
    use RefreshDatabase;

    protected Tenant $alfa;

    protected Tenant $beta;

    protected User $platform;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('installation_state')->update(['completed_at' => now()]);

        $this->alfa = $this->tenant('Alfa');
        $this->beta = $this->tenant('Beta');
        $this->platform = User::factory()->withoutOrganization()->create(['name' => 'Platform Boss', 'is_super_admin' => true]);
    }

    protected function tenant(string $name): Tenant
    {
        $organization = Organization::factory()->create(['name' => "{$name} s.r.o.", 'slug' => strtolower($name)]);
        $user = fn (string $who, OrganizationRole $role = OrganizationRole::Member) => User::factory()
            ->in($organization, $role)
            ->create(['name' => "{$name} {$who}", 'email' => strtolower("{$who}@{$name}.test")]);

        $admin = $user('admin', OrganizationRole::Admin);
        $owner = $user('owner');
        $worker = $user('worker');

        $queue = VirtualQueue::factory()->create([
            'organization_id' => $organization->id,
            'user_id' => $owner->id,
            'name' => "Fronta {$name}",
        ]);
        $point = ServicePoint::factory()->for($queue)->create(['name' => "Okno {$name}"]);
        $assignment = RoleAssignment::factory()->create([
            'user_id' => $worker->id,
            'role' => Role::ServicePointWorker,
            'virtual_queue_id' => $queue->id,
            'service_point_id' => $point->id,
        ]);

        $session = (new OpenQueueSession)($queue, $owner);
        (new JoinQueue)($session);

        return new Tenant($organization, $admin, $owner, $worker, $queue, $point, $assignment, $session);
    }

    protected function joinTo(QueueSession $session): void
    {
        (new JoinQueue)($session);
    }
}
