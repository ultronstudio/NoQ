<?php

namespace Tests\Feature\Queue;

use App\Actions\Queue\CallNextEntry;
use App\Actions\Queue\CancelEntry;
use App\Actions\Queue\JoinQueue;
use App\Actions\Queue\MarkEntryNoShow;
use App\Actions\Queue\OpenQueueSession;
use App\Actions\Queue\StartServingEntry;
use App\Enums\QueueEntryStatus;
use App\Enums\StatusChangeActor;
use App\Exceptions\Queue\InvalidQueueEntryTransitionException;
use App\Exceptions\Queue\InvalidServicePointException;
use App\Livewire\Queue\Show;
use App\Models\QueueEntry;
use App\Models\QueueSession;
use App\Models\ServicePoint;
use App\Models\User;
use App\Models\VirtualQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class NoShowTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private VirtualQueue $queue;

    private ServicePoint $point;

    private QueueSession $session;

    private QueueEntry $entry;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-01-11 08:00:00');
        $this->owner = User::factory()->create();
        $this->queue = VirtualQueue::factory()->for($this->owner)->create();
        $this->point = ServicePoint::factory()->staffed()->for($this->queue)->create();
        $this->session = (new OpenQueueSession)($this->queue, $this->owner);
        (new JoinQueue)($this->session);
        (new JoinQueue)($this->session);
        $this->entry = (new CallNextEntry)($this->session, $this->owner, $this->point);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function after(int $minutes, int $seconds = 0): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-11 08:00:00')->addMinutes($minutes)->addSeconds($seconds));
    }

    public function test_an_operator_may_not_give_up_before_the_fourth_minute(): void
    {
        $this->after(3, 59);

        $this->expectException(InvalidQueueEntryTransitionException::class);
        (new MarkEntryNoShow)($this->entry, $this->owner);
    }

    public function test_an_operator_may_give_up_after_the_fourth_minute(): void
    {
        $this->after(4);

        (new MarkEntryNoShow)($this->entry, $this->owner);

        $change = $this->entry->statusChanges()->latest('id')->first();
        $this->assertSame([QueueEntryStatus::NoShow, StatusChangeActor::Operator], [$change->to_status, $change->actor]);
    }

    public function test_the_system_gives_up_at_the_fifth_minute(): void
    {
        $this->after(4, 59);
        $this->artisan('noq:sync-schedules')->assertSuccessful();
        $this->assertSame(QueueEntryStatus::Called, $this->entry->refresh()->status);

        $this->after(5);
        $this->artisan('noq:sync-schedules')->assertSuccessful();

        $this->assertSame(QueueEntryStatus::NoShow, $this->entry->refresh()->status);
        $this->assertSame(StatusChangeActor::System, $this->entry->statusChanges()->latest('id')->first()->actor);
    }

    public function test_a_visitor_being_served_never_expires(): void
    {
        (new StartServingEntry)($this->entry, $this->owner);

        $this->after(60);
        $this->artisan('noq:sync-schedules');

        $this->assertSame(QueueEntryStatus::Serving, $this->entry->refresh()->status);
    }

    public function test_the_counter_is_busy_while_serving_and_free_after_expiry(): void
    {
        try {
            (new CallNextEntry)($this->session, $this->owner, $this->point);
            $this->fail('Called to a busy counter.');
        } catch (InvalidServicePointException) {
        }

        // Without cron: the next call itself expires the overdue one first.
        $this->after(5);
        $next = (new CallNextEntry)($this->session, $this->owner, $this->point);

        $this->assertSame(2, $next->number);
        $this->assertSame(QueueEntryStatus::NoShow, $this->entry->refresh()->status);
    }

    public function test_a_visitor_cannot_cancel_while_being_served(): void
    {
        (new StartServingEntry)($this->entry, $this->owner);

        $this->expectException(InvalidQueueEntryTransitionException::class);
        (new CancelEntry)($this->entry);
    }

    public function test_the_console_walks_a_ticket_through_its_states(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(Show::class, ['virtualQueue' => $this->queue])
            ->assertSee('Přivolán')
            ->assertSeeHtml('data-countdown="300"')
            ->assertSee('Žádná volná přepážka')
            ->call('noShowEntry', $this->entry->id, 'Odešel z budovy')
            ->assertDispatched('toast', variant: 'error')
            ->call('startServing', $this->entry->id)
            ->assertSee('Obsluhován')
            ->call('completeEntry', $this->entry->id)
            ->assertDispatched('toast', variant: 'success')
            ->assertDontSee('Žádná volná přepážka');
    }
}
