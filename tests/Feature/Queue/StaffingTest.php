<?php

namespace Tests\Feature\Queue;

use App\Actions\Access\AssignRole;
use App\Actions\Queue\CallNextEntry;
use App\Actions\Queue\JoinQueue;
use App\Actions\Queue\OpenQueueSession;
use App\Actions\Queue\ServicePointManager;
use App\Enums\Role;
use App\Exceptions\Queue\InvalidServicePointException;
use App\Exceptions\Queue\QueueDomainException;
use App\Livewire\Queue\Lifecycle;
use App\Livewire\Queue\Show;
use App\Models\ServicePoint;
use App\Models\User;
use App\Models\VirtualQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class StaffingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private VirtualQueue $queue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->queue = VirtualQueue::factory()->for($this->owner)->create();
    }

    private function assign(User $user, ServicePoint $point): void
    {
        (new AssignRole)($point->virtualQueue, $user, Role::ServicePointWorker, $point->id);
    }

    public function test_a_person_can_work_at_only_one_service_point_across_all_queues(): void
    {
        $worker = User::factory()->create();
        $this->assign($worker, ServicePoint::factory()->for($this->queue)->create());

        foreach ([ServicePoint::factory()->for($this->queue)->create(), ServicePoint::factory()->create()] as $second) {
            try {
                $this->assign($worker, $second);
                $this->fail('Assigned to a second service point.');
            } catch (QueueDomainException) {
            }
        }

        $this->assertSame(1, $worker->roleAssignments()->count());
    }

    public function test_archiving_a_point_frees_its_worker(): void
    {
        $worker = User::factory()->create();
        $first = ServicePoint::factory()->for($this->queue)->create();
        $this->assign($worker, $first);

        (new ServicePointManager)->archive($first);
        $this->assign($worker, ServicePoint::factory()->for($this->queue)->create());

        $this->assertSame(1, $worker->roleAssignments()->count());
    }

    public function test_restoring_a_queue_never_leaves_a_person_at_two_points(): void
    {
        $worker = User::factory()->create();
        $this->assign($worker, ServicePoint::factory()->for($this->queue)->create());
        $this->queue->forceFill(['archived_at' => now()])->save();
        $this->assign($worker, ServicePoint::factory()->create());
        $this->actingAs($this->owner);

        Livewire::test(Lifecycle::class, ['virtualQueue' => $this->queue])->call('restore');

        $this->assertSame(1, $worker->roleAssignments()->count());
    }

    public function test_nobody_is_sent_to_an_unstaffed_inactive_or_archived_point(): void
    {
        $session = (new OpenQueueSession)($this->queue, $this->owner);
        (new JoinQueue)($session);

        $unstaffed = ServicePoint::factory()->for($this->queue)->create();
        $inactive = ServicePoint::factory()->staffed()->inactive()->for($this->queue)->create();
        $archived = ServicePoint::factory()->staffed()->for($this->queue)->create(['archived_at' => now()]);
        $absent = ServicePoint::factory()->for($this->queue)->create();
        $this->assign(User::factory()->create(), $absent);
        $absent->roleAssignments()->sole()->user->forceFill(['deactivated_at' => now()])->save();

        foreach ([$unstaffed, $inactive, $archived, $absent] as $point) {
            try {
                (new CallNextEntry)($session, $this->owner, $point);
                $this->fail("Called to point {$point->id}.");
            } catch (InvalidServicePointException) {
            }
        }

        $this->actingAs($this->owner);
        Livewire::test(Show::class, ['virtualQueue' => $this->queue])
            ->assertSee('Žádné aktivní obslužné místo nemá pracovníka.')
            ->call('callNext')
            ->assertDispatched('toast', variant: 'error');

        $this->assertSame(0, $session->entries()->whereNotNull('service_point_id')->count());
    }
}
