<?php

namespace Tests\Feature\Public;

use App\Actions\Queue\CallNextEntry;
use App\Actions\Queue\CloseQueueSession;
use App\Actions\Queue\CompleteEntry;
use App\Actions\Queue\JoinQueue;
use App\Actions\Queue\StartServingEntry;
use App\Enums\QueueEntryStatus;
use App\Exceptions\Queue\InvalidQueueEntryTransitionException;
use App\Livewire\Public\QueueTicket;
use App\Models\QueueEntry;
use App\Models\QueueSession;
use App\Models\ServicePoint;
use App\Models\User;
use App\Models\VirtualQueue;
use App\Support\Queue\TrackingToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class VisitorSecurityTest extends TestCase
{
    use RefreshDatabase;

    private VirtualQueue $queue;

    private QueueSession $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->queue = VirtualQueue::factory()->create();
        $this->session = QueueSession::factory()->for($this->queue)->create();
    }

    private function visitor(string $token, ?VirtualQueue $queue = null): mixed
    {
        $queue ??= $this->queue;
        // One test process, many browsers: forget what the previous one was sent.
        app('cookie')->flushQueuedCookies();

        return Livewire::withCookies(["noq_ticket_{$queue->id}" => $token])
            ->test(QueueTicket::class, ['virtualQueue' => $queue]);
    }

    public function test_the_public_page_issues_an_http_only_token_cookie_and_is_not_cacheable(): void
    {
        $response = $this->get(route('queue.public', $this->queue));

        $response->assertOk()->assertCookie("noq_ticket_{$this->queue->id}");
        $this->assertTrue($response->getCookie("noq_ticket_{$this->queue->id}")->isHttpOnly());
        $this->assertSame('lax', $response->getCookie("noq_ticket_{$this->queue->id}")->getSameSite());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_the_ticket_cookie_is_secure_over_https(): void
    {
        config(['session.secure' => true]);
        $this->app->forgetInstance('cookie');

        $response = $this->get(str_replace('http://', 'https://', route('queue.public', $this->queue)));

        $this->assertTrue($response->getCookie("noq_ticket_{$this->queue->id}")->isSecure());
    }

    public function test_repeated_joins_with_the_same_token_create_one_ticket(): void
    {
        $token = TrackingToken::generate()->raw;

        $this->visitor($token)->call('join')->call('join');
        $this->visitor($token)->call('join');

        $this->assertSame(1, $this->session->entries()->count());
    }

    public function test_the_raw_token_never_appears_in_the_html_or_snapshot(): void
    {
        $token = TrackingToken::generate()->raw;

        $component = $this->visitor($token)->call('join')->assertSee('#1');

        $this->assertStringNotContainsString($token, $component->html());
        $this->assertStringNotContainsString($token, json_encode($component->snapshot));
        $this->assertStringNotContainsString(TrackingToken::hash($token), $component->html());
        $this->assertSame(TrackingToken::hash($token), QueueEntry::query()->sole()->tracking_token_hash);
    }

    public function test_the_queue_id_cannot_be_tampered_with(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->visitor(TrackingToken::generate()->raw)->set('virtualQueueId', VirtualQueue::factory()->create()->id);
    }

    public function test_a_ticket_token_gives_no_access_through_another_queue(): void
    {
        $token = TrackingToken::generate()->raw;
        $entry = (new JoinQueue)($this->session, $token)->entry;
        $other = VirtualQueue::factory()->create();
        QueueSession::factory()->for($other)->create();

        $this->visitor($token, $other)->assertDontSee('Vaše pořadové číslo')->call('cancel', 'Změna plánů');

        $this->assertSame(QueueEntryStatus::Waiting, $entry->refresh()->status);
    }

    public function test_after_a_finished_ticket_the_visitor_gets_exactly_one_new_one(): void
    {
        $token = TrackingToken::generate()->raw;
        $first = (new JoinQueue)($this->session, $token);
        (new CompleteEntry)((new StartServingEntry)((new CallNextEntry)($this->session)));

        // Two parallel requests still carrying the old cookie agree on the successor token.
        $second = (new JoinQueue)($this->session, $first->trackingToken);
        $third = (new JoinQueue)($this->session, $first->trackingToken);

        $this->assertTrue($second->created);
        $this->assertFalse($third->created);
        $this->assertTrue($second->entry->is($third->entry));
        $this->assertSame(2, $this->session->entries()->count());
    }

    public function test_join_attempts_are_rate_limited_per_visitor_but_not_for_the_whole_address(): void
    {
        config(['noq.rate_limits.join_per_visitor' => 2]);
        $token = TrackingToken::generate()->raw;

        $this->visitor($token)->call('join')->call('join')->call('join')->assertHasErrors('join');
        // Somebody else behind the same IP is unaffected.
        $this->visitor(TrackingToken::generate()->raw)->call('join')->assertHasNoErrors();

        $this->assertSame(2, $this->session->entries()->count());
    }

    public function test_the_per_address_limit_stops_cookie_clearing_abuse(): void
    {
        config(['noq.rate_limits.join_per_address' => 3]);

        foreach (range(1, 5) as $i) {
            $this->visitor(TrackingToken::generate()->raw)->call('join');
        }

        $this->assertSame(3, $this->session->entries()->count());
    }

    public function test_a_full_queue_offers_no_join_button_and_rejects_the_call(): void
    {
        $this->queue->update(['max_waiting' => 1]);
        (new JoinQueue)($this->session);

        $this->visitor(TrackingToken::generate()->raw)
            ->assertSee('Plná kapacita')
            ->assertDontSee('Vstoupit do fronty')
            ->call('join')
            ->assertHasErrors('join');

        $this->assertSame(1, $this->session->entries()->count());
    }

    public function test_closing_the_run_cancels_waiting_tickets_and_tells_the_visitor(): void
    {
        $token = TrackingToken::generate()->raw;
        $entry = (new JoinQueue)($this->session, $token)->entry;

        (new CloseQueueSession)($this->session, User::factory()->create());

        $this->assertSame(QueueEntryStatus::Cancelled, $entry->refresh()->status);
        $this->assertSame('system', $entry->statusChanges()->latest('id')->first()->actor->value);
        $this->visitor($token)->assertSee('Provoz fronty byl ukončen');
    }

    public function test_entries_of_a_closed_run_cannot_be_changed(): void
    {
        $entry = QueueEntry::factory()->for(QueueSession::factory()->closed(), 'session')->create();

        $this->expectException(InvalidQueueEntryTransitionException::class);

        (new CompleteEntry)($entry);
    }

    public function test_an_archived_queue_accepts_nobody(): void
    {
        $this->queue->forceFill(['archived_at' => now()])->save();

        $this->visitor(TrackingToken::generate()->raw)
            ->assertSee('Tato fronta už byla ukončena')
            ->call('join')
            ->assertHasErrors('join');

        $this->assertSame(0, $this->session->entries()->count());
    }

    public function test_a_manual_queue_shows_no_misleading_position(): void
    {
        $this->queue->update(['service_strategy' => 'manual']);

        $this->visitor(TrackingToken::generate()->raw)
            ->call('join')
            ->assertSee('Pořadí určuje obsluha')
            ->assertDontSee('Pozice ve frontě');
    }

    public function test_a_called_visitor_sees_the_service_point_and_its_location(): void
    {
        $token = TrackingToken::generate()->raw;
        (new JoinQueue)($this->session, $token);
        $point = ServicePoint::factory()->staffed()->for($this->queue)->create(['name' => 'Okénko 7', 'location' => '2. patro']);
        (new CallNextEntry)($this->session, null, $point);

        $this->visitor($token)->assertSee('Jste na řadě')->assertSee('Okénko 7')->assertSee('2. patro');
    }
}
