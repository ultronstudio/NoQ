<?php

namespace Tests\Feature\Queue;

use App\Actions\Queue\CallNextEntry;
use App\Actions\Queue\CloseQueueSession;
use App\Actions\Queue\CompleteEntry;
use App\Actions\Queue\JoinQueue;
use App\Actions\Queue\OpenQueueSession;
use App\Actions\Queue\StartServingEntry;
use App\Actions\Queue\SyncQueueSchedule;
use App\Enums\QueueSessionStatus;
use App\Exceptions\Queue\NoWaitingQueueEntriesException;
use App\Exceptions\Queue\QueueSessionStateException;
use App\Livewire\Queue\Settings;
use App\Models\User;
use App\Models\VirtualQueue;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class QueueConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        // Monday 2027-01-11 09:00 in Prague (08:00 UTC).
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-11 08:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function queue(array $attributes = []): VirtualQueue
    {
        return VirtualQueue::factory()->for($this->owner)->create($attributes);
    }

    private function mondayHours(VirtualQueue $queue, string $from = '09:00', string $to = '12:00'): VirtualQueue
    {
        $queue->openingHours()->create(['weekday' => 1, 'opens_at' => $from, 'closes_at' => $to]);

        return $queue->load('openingHours');
    }

    public function test_opening_hours_are_enforced_when_joining_in_the_queue_timezone(): void
    {
        $queue = $this->mondayHours($this->queue());
        $session = (new OpenQueueSession)($queue, $this->owner);

        (new JoinQueue)($session); // 09:00 local, the first allowed minute

        Carbon::setTestNow(CarbonImmutable::parse('2027-01-11 11:00', 'UTC')); // 12:00 local: closed

        $this->expectException(QueueSessionStateException::class);
        (new JoinQueue)($session);
    }

    public function test_opening_hours_follow_daylight_saving_time(): void
    {
        $queue = $this->mondayHours($this->queue());

        // Summer: 09:00 Prague is 07:00 UTC.
        $this->assertTrue($queue->schedule()->isOpenAt(CarbonImmutable::parse('2027-07-12 07:00', 'UTC')));
        $this->assertFalse($queue->schedule()->isOpenAt(CarbonImmutable::parse('2027-07-12 06:59', 'UTC')));
        // Tuesday has no hours; the next opening is the following Monday.
        $this->assertSame(
            '2027-07-19 07:00',
            $queue->schedule()->nextOpeningAfter(CarbonImmutable::parse('2027-07-13 10:00', 'UTC'))->utc()->format('Y-m-d H:i'),
        );
    }

    public function test_a_one_time_queue_allows_a_single_run_within_its_dates(): void
    {
        $queue = $this->queue(['operation_mode' => 'one_time', 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)]);
        $session = (new OpenQueueSession)($queue, $this->owner);

        try {
            (new JoinQueue)($session);
            $this->fail('Joined before the start.');
        } catch (QueueSessionStateException) {
        }

        (new CloseQueueSession)($session, $this->owner);

        $this->expectException(QueueSessionStateException::class);
        (new OpenQueueSession)($queue, $this->owner);
    }

    public function test_a_finished_one_time_queue_cannot_be_opened(): void
    {
        $queue = $this->queue(['operation_mode' => 'one_time', 'ends_at' => now()->subMinute()]);

        $this->expectException(QueueSessionStateException::class);
        (new OpenQueueSession)($queue, $this->owner);
    }

    public function test_numbering_follows_start_number_prefix_and_reset_rule(): void
    {
        $perSession = $this->queue(['start_number' => 100, 'ticket_prefix' => 'A']);
        $never = $this->queue(['number_reset' => 'never']);
        $daily = $this->queue(['number_reset' => 'daily']);

        foreach ([$perSession, $never, $daily] as $queue) {
            $session = (new OpenQueueSession)($queue, $this->owner);
            (new JoinQueue)($session);
            (new JoinQueue)($session);
            (new CloseQueueSession)($session, $this->owner);
        }

        $next = fn (VirtualQueue $queue) => (new OpenQueueSession)($queue, $this->owner);
        $second = $next($perSession);
        $this->assertSame(100, $second->next_number);
        $this->assertSame('A100', $second->ticketLabel((new JoinQueue)($second)->entry->number));
        $this->assertSame(3, $next($never)->next_number);

        $sameDay = $next($daily);
        $this->assertSame(3, $sameDay->next_number);
        (new CloseQueueSession)($sameDay, $this->owner);

        // 00:30 local the next day is still the previous date in UTC.
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-11 23:30', 'UTC'));
        $this->assertSame(1, $next($daily)->next_number);
    }

    public function test_changing_the_prefix_does_not_relabel_an_existing_run(): void
    {
        $queue = $this->queue(['ticket_prefix' => 'A']);
        $session = (new OpenQueueSession)($queue, $this->owner);
        $queue->update(['ticket_prefix' => 'B']);

        $this->assertSame('A5', $session->refresh()->ticketLabel(5));
    }

    public function test_the_manual_strategy_calls_only_the_chosen_entry(): void
    {
        $queue = $this->queue(['service_strategy' => 'manual']);
        $session = (new OpenQueueSession)($queue, $this->owner);
        (new JoinQueue)($session);
        $second = (new JoinQueue)($session)->entry;

        $this->assertTrue((new CallNextEntry)($session, entryId: $second->id)->is($second));

        $this->expectException(NoWaitingQueueEntriesException::class);
        (new CallNextEntry)($session);
    }

    public function test_fifo_refuses_to_skip_the_line(): void
    {
        $session = (new OpenQueueSession)($this->queue(), $this->owner);
        (new JoinQueue)($session);
        $second = (new JoinQueue)($session)->entry;

        $this->expectException(NoWaitingQueueEntriesException::class);
        (new CallNextEntry)($session, entryId: $second->id);
    }

    public function test_the_schedule_opens_and_closes_runs_automatically(): void
    {
        $queue = $this->mondayHours($this->queue(['auto_session' => true]));
        $sync = new SyncQueueSchedule;

        $sync($queue);
        $sync($queue);
        $session = $queue->sessions()->sole();
        $this->assertNull($session->opened_by_user_id);
        (new JoinQueue)($session);

        Carbon::setTestNow(CarbonImmutable::parse('2027-01-11 11:00', 'UTC'));
        $this->artisan('noq:sync-schedules')->assertSuccessful();

        $this->assertSame(QueueSessionStatus::Closed, $session->refresh()->status);
        $this->assertSame('cancelled', $session->entries()->sole()->status->value);
    }

    public function test_a_run_closed_by_hand_is_not_reopened_in_the_same_window(): void
    {
        $queue = $this->mondayHours($this->queue(['auto_session' => true]));
        (new SyncQueueSchedule)($queue);
        (new CloseQueueSession)($queue->sessions()->sole(), $this->owner);

        (new SyncQueueSchedule)($queue);

        $this->assertSame(1, $queue->sessions()->count());
    }

    public function test_automatic_closing_waits_for_the_visitor_being_served(): void
    {
        $queue = $this->mondayHours($this->queue(['auto_session' => true]));
        (new SyncQueueSchedule)($queue);
        $session = $queue->sessions()->sole();
        (new JoinQueue)($session);
        $entry = (new StartServingEntry)((new CallNextEntry)($session));

        Carbon::setTestNow(CarbonImmutable::parse('2027-01-11 12:00', 'UTC'));
        (new SyncQueueSchedule)($queue);
        $this->assertSame(QueueSessionStatus::Open, $session->refresh()->status);

        (new CompleteEntry)($entry);
        (new SyncQueueSchedule)($queue);
        $this->assertSame(QueueSessionStatus::Closed, $session->refresh()->status);
    }

    public function test_issuing_tickets_never_moves_the_opening_time_of_a_run(): void
    {
        // Regression: MariaDB silently added ON UPDATE CURRENT_TIMESTAMP to opened_at.
        $session = (new OpenQueueSession)($this->queue(), $this->owner);
        Carbon::setTestNow(now()->addHour());
        (new JoinQueue)($session);

        $this->assertSame('2027-01-11 08:00', $session->refresh()->opened_at->format('Y-m-d H:i'));
    }

    public function test_settings_save_converts_local_times_and_stores_opening_hours(): void
    {
        $queue = $this->queue();
        $this->actingAs($this->owner);

        Livewire::test(Settings::class, ['virtualQueue' => $queue])
            ->set('operationMode', 'one_time')
            ->set('startsAt', '2027-07-01T08:00')
            ->set('endsAt', '2027-07-01T15:00')
            ->set('autoSession', true)
            ->set('ticketPrefix', 'ČŠ')
            ->call('save')
            ->assertHasNoErrors();

        $queue->refresh();
        $this->assertSame('2027-07-01 06:00', $queue->starts_at->format('Y-m-d H:i'));
        $this->assertTrue($queue->auto_session);

        Livewire::test(Settings::class, ['virtualQueue' => $queue])
            ->assertSet('startsAt', '2027-07-01T08:00')
            ->set('operationMode', 'recurring')
            ->set('hours.3.enabled', true)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame([3], $queue->openingHours()->pluck('weekday')->all());
        $this->assertNull($queue->refresh()->starts_at);
    }

    public function test_settings_reject_invalid_values(): void
    {
        $this->actingAs($this->owner);
        $component = fn () => Livewire::test(Settings::class, ['virtualQueue' => $this->queue()]);

        $component()->set('name', str_repeat('a', 121))->call('save')->assertHasErrors('name');
        $component()->set('timezone', 'Mars/Base')->call('save')->assertHasErrors('timezone');
        $component()->set('ticketPrefix', '<b>')->call('save')->assertHasErrors('ticketPrefix');
        $component()->set('startNumber', 0)->call('save')->assertHasErrors('startNumber');
        $component()->set('serviceStrategy', 'lifo')->call('save')->assertHasErrors('serviceStrategy');
        $component()->set('autoSession', true)->call('save')->assertHasErrors('autoSession');
        $component()->set('hours.1.enabled', true)->set('hours.1.from', '12:00')->set('hours.1.to', '08:00')
            ->call('save')->assertHasErrors('hours.1.to');
        $component()->set('operationMode', 'one_time')->set('startsAt', '2027-02-02T10:00')->set('endsAt', '2027-02-01T10:00')
            ->call('save')->assertHasErrors('endsAt');
    }

    public function test_an_archived_queue_cannot_be_edited(): void
    {
        $queue = VirtualQueue::factory()->archived()->for($this->owner)->create();
        $this->actingAs($this->owner);

        Livewire::test(Settings::class, ['virtualQueue' => $queue])->set('name', 'X')->call('save')->assertForbidden();
    }
}
