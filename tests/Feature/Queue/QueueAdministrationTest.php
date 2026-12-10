<?php

namespace Tests\Feature\Queue;

use App\Actions\Queue\ArchiveQueue;
use App\Actions\Queue\CallNextEntry;
use App\Actions\Queue\CloseQueueSession;
use App\Actions\Queue\CompleteEntry;
use App\Actions\Queue\JoinQueue;
use App\Actions\Queue\OpenQueueSession;
use App\Actions\Queue\ServicePointManager;
use App\Actions\Queue\StartServingEntry;
use App\Enums\QueueEntryStatus;
use App\Exceptions\Queue\InvalidServicePointException;
use App\Exceptions\Queue\QueueDomainException;
use App\Exceptions\Queue\QueueSessionStateException;
use App\Livewire\Dashboard\QueueOverviewTable;
use App\Livewire\Queue\Lifecycle;
use App\Livewire\Queue\ServicePoints;
use App\Livewire\Queue\SessionEntries;
use App\Livewire\Queue\SessionHistory;
use App\Livewire\Queue\Show;
use App\Livewire\Queue\TeamAccess;
use App\Models\QueueSession;
use App\Models\RoleAssignment;
use App\Models\ServicePoint;
use App\Models\User;
use App\Models\VirtualQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class QueueAdministrationTest extends TestCase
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

    private function supervisor(): User
    {
        $user = User::factory()->create();
        RoleAssignment::factory()->queueSupervisor()->create(['user_id' => $user->id, 'virtual_queue_id' => $this->queue->id]);

        return $user;
    }

    private function worker(ServicePoint $point): User
    {
        $user = User::factory()->create();
        RoleAssignment::factory()->servicePointWorker()->create([
            'user_id' => $user->id, 'virtual_queue_id' => $point->virtual_queue_id, 'service_point_id' => $point->id,
        ]);

        return $user;
    }

    public function test_a_service_point_cannot_receive_a_second_visitor_while_busy(): void
    {
        $point = ServicePoint::factory()->staffed()->for($this->queue)->create();
        $session = (new OpenQueueSession)($this->queue, $this->owner);
        (new JoinQueue)($session);
        (new JoinQueue)($session);
        (new CallNextEntry)($session, null, $point);

        $this->expectException(InvalidServicePointException::class);
        (new CallNextEntry)($session, null, $point);
    }

    public function test_a_busy_service_point_cannot_be_deactivated_archived_or_deleted(): void
    {
        $point = ServicePoint::factory()->staffed()->for($this->queue)->create();
        $session = (new OpenQueueSession)($this->queue, $this->owner);
        (new JoinQueue)($session);
        (new CallNextEntry)($session, null, $point);
        $manager = new ServicePointManager;

        foreach ([fn () => $manager->setActive($point, false), fn () => $manager->archive($point), fn () => $manager->delete($point)] as $change) {
            try {
                $change();
                $this->fail('A busy service point was changed.');
            } catch (QueueDomainException) {
            }
        }

        $this->assertTrue($point->refresh()->is_active);
    }

    public function test_a_service_point_with_history_is_archived_not_deleted(): void
    {
        $point = ServicePoint::factory()->staffed()->for($this->queue)->create();
        $session = (new OpenQueueSession)($this->queue, $this->owner);
        (new JoinQueue)($session);
        (new CompleteEntry)((new StartServingEntry)((new CallNextEntry)($session, null, $point)));
        $manager = new ServicePointManager;

        $manager->archive($point);
        $this->assertNotNull($point->refresh()->archived_at);
        $this->assertSame($point->id, $session->entries()->sole()->service_point_id);

        $this->expectException(InvalidServicePointException::class);
        $manager->delete($point);
    }

    public function test_service_points_can_be_managed_from_the_page(): void
    {
        $first = ServicePoint::factory()->for($this->queue)->create(['name' => 'A', 'sort_order' => 0]);
        $second = ServicePoint::factory()->for($this->queue)->create(['name' => 'B', 'sort_order' => 0]);
        $worker = User::factory()->create();
        $this->actingAs($this->owner);

        $component = Livewire::test(ServicePoints::class, ['virtualQueue' => $this->queue])
            ->set('name', 'C')->set('location', 'dveře 3')->call('add')->assertHasNoErrors()
            ->call('move', $second->id, -1)
            ->call('edit', $first->id)->set('editName', 'Nové jméno')->call('save')->assertHasNoErrors()
            ->set("workerEmails.{$first->id}", $worker->email)->call('addWorker', $first->id)->assertHasNoErrors();

        $this->assertSame(['B', 'Nové jméno', 'C'], $this->queue->servicePoints()->orderBy('sort_order')->pluck('name')->all());
        $assignment = $worker->roleAssignments()->sole();

        $component->call('removeWorker', $assignment->id, 'Změna směny');
        $this->assertSame(0, $worker->roleAssignments()->count());

        $component->call('delete', $second->id, 'Vytvořeno omylem');
        $this->assertModelMissing($second);
    }

    public function test_service_points_of_another_queue_are_out_of_reach(): void
    {
        $foreign = ServicePoint::factory()->create();
        $this->actingAs($this->owner);

        Livewire::test(ServicePoints::class, ['virtualQueue' => $this->queue])
            ->call('deactivate', $foreign->id, 'Přestávka')
            ->assertStatus(404);

        $this->assertTrue($foreign->refresh()->is_active);
    }

    public function test_a_worker_may_not_manage_service_points(): void
    {
        $this->actingAs($this->worker(ServicePoint::factory()->for($this->queue)->create()));

        Livewire::test(ServicePoints::class, ['virtualQueue' => $this->queue])->assertForbidden();
        $this->get(route('queue.service-points', $this->queue))->assertForbidden();
        $this->get(route('queue.settings', $this->queue))->assertForbidden();
        $this->get(route('queue.sessions', $this->queue))->assertForbidden();
        $this->get(route('queue.access', $this->queue))->assertForbidden();
    }

    public function test_archiving_a_running_queue_needs_explicit_confirmation_and_keeps_history(): void
    {
        $session = (new OpenQueueSession)($this->queue, $this->owner);
        (new JoinQueue)($session);

        try {
            (new ArchiveQueue)($this->queue, $this->owner);
            $this->fail('Archived without confirmation.');
        } catch (QueueDomainException) {
        }

        (new ArchiveQueue)($this->queue, $this->owner, closeActiveSession: true);

        $this->assertTrue($this->queue->refresh()->isArchived());
        $this->assertSame(1, $session->entries()->where('status', QueueEntryStatus::Cancelled)->count());

        $this->expectException(QueueSessionStateException::class);
        (new OpenQueueSession)($this->queue, $this->owner);
    }

    public function test_the_owner_can_restore_and_only_never_used_queues_can_be_deleted(): void
    {
        $this->actingAs($this->owner);
        $component = Livewire::test(Lifecycle::class, ['virtualQueue' => $this->queue])->call('archive', false, 'Akce skončila');
        $this->assertTrue($this->queue->refresh()->isArchived());

        $component->call('restore');
        $this->assertFalse($this->queue->refresh()->isArchived());

        QueueSession::factory()->closed()->for($this->queue)->create();
        $component->call('destroy', 'Vytvořeno omylem');
        $this->assertModelExists($this->queue);

        $unused = VirtualQueue::factory()->for($this->owner)->create();
        Livewire::test(Lifecycle::class, ['virtualQueue' => $unused])->call('destroy', 'Vytvořeno omylem');
        $this->assertModelMissing($unused);
    }

    public function test_a_delegated_supervisor_cannot_archive_delete_or_take_over_the_queue(): void
    {
        $this->actingAs($this->supervisor());

        Livewire::test(Lifecycle::class, ['virtualQueue' => $this->queue])->assertForbidden();
        $this->assertFalse(auth()->user()->can('delete', $this->queue));
        $this->get(route('users.index'))->assertForbidden();
    }

    public function test_the_owner_can_transfer_ownership_to_an_active_user_only(): void
    {
        $next = User::factory()->create();
        $inactive = User::factory()->create(['deactivated_at' => now()]);
        $this->actingAs($this->owner);

        Livewire::test(Lifecycle::class, ['virtualQueue' => $this->queue])
            ->set('ownerEmail', $inactive->email)->call('transferOwnership')->assertHasErrors('ownerEmail')
            ->set('ownerEmail', $next->email)->call('transferOwnership', 'Změna odpovědné osoby')->assertRedirect(route('dashboard'));

        $this->assertSame($next->id, $this->queue->refresh()->user_id);
    }

    public function test_run_history_is_listed_and_scoped_to_its_queue(): void
    {
        $session = (new OpenQueueSession)($this->queue, $this->owner);
        (new JoinQueue)($session);
        (new CloseQueueSession)($session, $this->owner);
        $foreign = QueueSession::factory()->create();
        $this->actingAs($this->owner);

        $this->get(route('queue.sessions', $this->queue))->assertOk();
        $this->get(route('queue.session', [$this->queue, $session]))->assertOk()->assertSee('Zrušen');
        $this->get(route('queue.session', [$this->queue, $foreign]))->assertNotFound();

        Livewire::test(SessionHistory::class, ['virtualQueue' => $this->queue])
            ->set('filter', 'active')->assertSee('Žádný provozní běh');
        Livewire::test(SessionEntries::class, ['session' => $session])
            ->set('status', 'completed')->assertSee('Žádné lístky');
        Livewire::test(SessionEntries::class, ['session' => $foreign])->assertForbidden();
    }

    public function test_the_console_cannot_be_pointed_at_another_queue(): void
    {
        $this->actingAs($this->owner);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(Show::class, ['virtualQueue' => $this->queue])
            ->set('virtualQueueId', VirtualQueue::factory()->create()->id);
    }

    public function test_entries_of_another_queue_cannot_be_acted_on_even_by_its_supervisor(): void
    {
        $other = VirtualQueue::factory()->for($this->owner)->create();
        $session = (new OpenQueueSession)($other, $this->owner);
        $entry = (new JoinQueue)($session)->entry;
        $this->actingAs($this->owner);

        Livewire::test(Show::class, ['virtualQueue' => $this->queue])->call('cancelEntry', $entry->id, 'x')->assertStatus(404);

        $this->assertSame(QueueEntryStatus::Waiting, $entry->refresh()->status);
    }

    public function test_revoked_access_stops_working_in_an_already_open_page(): void
    {
        $supervisor = $this->supervisor();
        $this->actingAs($supervisor);
        $console = Livewire::test(Show::class, ['virtualQueue' => $this->queue]);
        $access = Livewire::test(TeamAccess::class, ['virtualQueue' => $this->queue]);

        $supervisor->roleAssignments()->delete();

        $console->call('$refresh')->assertForbidden();
        $access->call('$refresh')->assertForbidden();
    }

    public function test_a_supervisor_cannot_revoke_an_assignment_of_another_queue(): void
    {
        $foreign = RoleAssignment::factory()->servicePointWorker()->create([
            'service_point_id' => ServicePoint::factory(),
        ]);
        $this->actingAs($this->owner);

        Livewire::test(TeamAccess::class, ['virtualQueue' => $this->queue])->call('revoke', $foreign->id, 'x')->assertStatus(404);

        $this->assertModelExists($foreign);
    }

    public function test_the_manual_console_calls_the_chosen_ticket_to_the_workers_own_point(): void
    {
        $this->queue->update(['service_strategy' => 'manual']);
        $point = ServicePoint::factory()->for($this->queue)->create();
        $session = (new OpenQueueSession)($this->queue, $this->owner);
        (new JoinQueue)($session);
        $second = (new JoinQueue)($session)->entry;
        $this->actingAs($this->worker($point));

        Livewire::test(Show::class, ['virtualQueue' => $this->queue])
            ->assertDontSee('Zavolat dalšího')
            ->call('callEntry', $second->id)
            ->assertDispatched('toast', variant: 'success');

        $this->assertSame($point->id, $second->refresh()->service_point_id);
    }

    public function test_the_dashboard_searches_filters_and_paginates(): void
    {
        VirtualQueue::factory()->for($this->owner)->count(16)->sequence(fn ($s) => ['name' => sprintf('Fronta %02d', $s->index)])->create();
        VirtualQueue::factory()->archived()->for($this->owner)->create(['name' => 'Stará fronta']);
        $this->actingAs($this->owner);

        Livewire::test(QueueOverviewTable::class)
            ->assertViewHas('queues', fn ($queues) => $queues->total() === 17 && $queues->count() === 15)
            ->set('search', 'fronta 07')
            ->assertViewHas('queues', fn ($queues) => $queues->total() === 1)
            ->set('search', '%')
            ->assertViewHas('queues', fn ($queues) => $queues->total() === 0)
            ->set('search', '')
            ->set('status', 'archived')
            ->assertSee('Stará fronta')
            ->assertViewHas('queues', fn ($queues) => $queues->total() === 1);
    }

    public function test_names_containing_html_are_escaped_exactly_once(): void
    {
        $this->queue->update(['name' => 'A & <b>B</b>']);

        $this->actingAs($this->owner)->get(route('queue.show', $this->queue))
            ->assertSee('<title>A &amp; &lt;b&gt;B&lt;/b&gt; | ', false)
            ->assertDontSee('<b>B</b>', false)
            ->assertDontSee('&amp;lt;', false);
    }
}
