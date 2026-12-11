<?php

namespace Tests\Feature\Queue;

use App\Actions\Queue\CallNextEntry;
use App\Actions\Queue\CompleteEntry;
use App\Actions\Queue\JoinQueue;
use App\Actions\Queue\OpenQueueSession;
use App\Actions\Queue\StartServingEntry;
use App\Enums\AuditAction;
use App\Enums\QueueEntryStatus;
use App\Enums\QueueSessionStatus;
use App\Livewire\Public\QueueTicket;
use App\Livewire\Queue\ServicePoints;
use App\Livewire\Queue\Show;
use App\Models\AuditLog;
use App\Models\ServicePoint;
use App\Models\User;
use App\Models\VirtualQueue;
use App\Support\Queue\TrackingToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ReasonTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private VirtualQueue $queue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['is_super_admin' => true]);
        $this->queue = VirtualQueue::factory()->for($this->owner)->create();
    }

    public function test_nothing_is_cancelled_paused_or_closed_without_a_reason(): void
    {
        $session = (new OpenQueueSession)($this->queue, $this->owner);
        $entry = (new JoinQueue)($session)->entry;
        $point = ServicePoint::factory()->for($this->queue)->create();
        $this->actingAs($this->owner);

        foreach (['', '   ', str_repeat('a', 501)] as $reason) {
            Livewire::test(Show::class, ['virtualQueue' => $this->queue])
                ->call('cancelEntry', $entry->id, $reason)
                ->call('pauseSession', $reason)
                ->call('closeSession', $reason)
                ->assertDispatched('toast', variant: 'error');
            Livewire::test(ServicePoints::class, ['virtualQueue' => $this->queue])
                ->call('deactivate', $point->id, $reason)
                ->call('delete', $point->id, $reason);
        }

        $this->assertSame(QueueEntryStatus::Waiting, $entry->refresh()->status);
        $this->assertSame(QueueSessionStatus::Open, $session->refresh()->status);
        $this->assertTrue($point->refresh()->is_active);
        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_the_reason_is_recorded_with_the_ticket_and_in_the_audit_log(): void
    {
        $session = (new OpenQueueSession)($this->queue, $this->owner);
        $first = (new JoinQueue)($session)->entry;
        $second = (new JoinQueue)($session)->entry;
        $this->actingAs($this->owner);

        // One character is enough: only emptiness and 500+ are refused.
        Livewire::test(Show::class, ['virtualQueue' => $this->queue])
            ->call('cancelEntry', $first->id, 'x')
            ->call('pauseSession', 'Přestávka na oběd')
            ->call('closeSession', 'Technická závada');

        $this->assertSame('x', $first->statusChanges()->latest('id')->first()->reason);
        $this->assertSame('Technická závada', $second->statusChanges()->latest('id')->first()->reason);
        $this->assertSame(
            [AuditAction::RunPaused, AuditAction::RunClosed],
            AuditLog::query()->orderBy('id')->get()->pluck('action')->all(),
        );
        $this->get(route('audit.index'))->assertOk()->assertSee('Přestávka na oběd');
        $this->get(route('queue.session', [$this->queue, $session]))->assertSee('Technická závada');
    }

    public function test_a_visitor_must_say_why_they_cancel(): void
    {
        $session = (new OpenQueueSession)($this->queue, $this->owner);
        $token = TrackingToken::generate()->raw;
        $entry = (new JoinQueue)($session, $token)->entry;
        $component = Livewire::withCookies(["noq_ticket_{$this->queue->id}" => $token])
            ->test(QueueTicket::class, ['virtualQueue' => $this->queue]);

        $component->call('cancel')->assertHasErrors('cancel');
        $this->assertSame(QueueEntryStatus::Waiting, $entry->refresh()->status);

        $component->call('cancel', 'Nevolnost');
        $this->assertSame('Nevolnost', $entry->statusChanges()->latest('id')->first()->reason);
    }

    public function test_impossible_actions_have_no_button_at_all(): void
    {
        $point = ServicePoint::factory()->staffed()->for($this->queue)->create();
        $session = (new OpenQueueSession)($this->queue, $this->owner);
        (new JoinQueue)($session);
        $this->actingAs($this->owner);
        $console = fn () => Livewire::test(Show::class, ['virtualQueue' => $this->queue]);

        $console()->assertSee('Zavolat dalšího')->assertSeeHtml('Zavřít frontu?');

        $entry = (new CallNextEntry)($session, $this->owner, $point);

        // Somebody is at the counter: no closing, no early no-show, no removal of the point.
        $console()->assertDontSee('Zavolat dalšího')
            ->assertDontSeeHtml('Zavřít frontu?')
            ->assertDontSeeHtml('Návštěvník nepřišel?');
        Livewire::test(ServicePoints::class, ['virtualQueue' => $this->queue])
            ->assertDontSeeHtml('Odstranit obslužné místo?')
            ->assertDontSeeHtml('Archivovat obslužné místo?')
            ->assertDontSeeHtml('Deaktivovat obslužné místo?');

        (new CompleteEntry)((new StartServingEntry)($entry));

        Livewire::test(ServicePoints::class, ['virtualQueue' => $this->queue])
            ->assertSeeHtml('Archivovat obslužné místo?')
            ->assertDontSeeHtml('Odstranit obslužné místo?');
    }

    public function test_calls_crafted_in_the_browser_are_refused_with_a_message(): void
    {
        $this->actingAs($this->owner);
        $console = Livewire::test(Show::class, ['virtualQueue' => $this->queue]);

        $console->call('callNext')->assertDispatched('toast', message: 'Fronta nemá aktivní provozní běh.');
        $console->call('closeSession', 'x')->assertDispatched('toast', message: 'Fronta nemá aktivní provozní běh.');

        ServicePoint::factory()->staffed()->for($this->queue)->create();
        (new OpenQueueSession)($this->queue, $this->owner);

        $console->call('callNext')->assertDispatched('toast', message: 'Nikdo nečeká.');

        $archived = ServicePoint::factory()->for($this->queue)->create(['archived_at' => now(), 'is_active' => false]);
        Livewire::test(ServicePoints::class, ['virtualQueue' => $this->queue])
            ->call('activate', $archived->id)
            ->assertDispatched('toast', message: 'Archivované místo nejprve obnovte.');
        $this->assertFalse($archived->refresh()->is_active);
    }

    public function test_only_super_admins_see_the_audit_log(): void
    {
        $this->actingAs(User::factory()->create())->get(route('audit.index'))->assertForbidden();
    }
}
