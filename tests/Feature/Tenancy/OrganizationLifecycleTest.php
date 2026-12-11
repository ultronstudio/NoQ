<?php

namespace Tests\Feature\Tenancy;

use App\Actions\Organizations\ChangeOrganizationStatus;
use App\Actions\Queue\CallNextEntry;
use App\Actions\Queue\JoinQueue;
use App\Actions\Queue\OpenQueueSession;
use App\Actions\Queue\ResumeQueueSession;
use App\Actions\Queue\StartServingEntry;
use App\Enums\AuditAction;
use App\Enums\OrganizationStatus;
use App\Enums\QueueEntryStatus;
use App\Enums\QueueSessionStatus;
use App\Exceptions\Queue\QueueDomainException;
use App\Livewire\Organization\Settings;
use App\Livewire\Platform\OrganizationDetail;
use App\Livewire\Platform\Overview;
use App\Livewire\Public\QueueTicket;
use App\Livewire\Queue\Show;
use App\Livewire\Users\AuditTrail;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\ServicePoint;
use App\Models\User;
use App\Models\VirtualQueue;
use App\Notifications\AccountLinkNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

class OrganizationLifecycleTest extends TenancyTestCase
{
    public function test_the_platform_founds_an_organization_and_invites_its_admin(): void
    {
        Notification::fake();
        $this->actingAs($this->platform);

        Livewire::test(Overview::class)->set('name', 'Gama a.s.')->call('create')->assertHasNoErrors();
        $organization = Organization::query()->where('slug', 'gama-as')->sole();
        $this->assertSame(OrganizationStatus::Active, $organization->status);
        $this->assertNotEmpty($organization->public_id);

        Livewire::test(OrganizationDetail::class, ['organization' => $organization])
            ->set('adminName', 'Gita Správcová')->set('adminEmail', 'gita@gama.test')->call('addAdmin')->assertHasNoErrors();

        $admin = User::query()->where('email', 'gita@gama.test')->sole();
        $this->assertTrue($admin->activation_pending);
        $this->assertTrue($admin->memberships()->where('organization_id', $organization->id)->where('role', 'admin')->exists());
        Notification::assertSentTo($admin, AccountLinkNotification::class);
        $this->assertTrue(AuditLog::query()->where('is_platform', true)->where('action', AuditAction::OrganizationCreated)->exists());

        $this->get(route('platform.index'))->assertOk()->assertSee('Gama a.s.')->assertSee('Alfa s.r.o.');
        Livewire::test(Overview::class)
            ->assertViewHas('servicePoints', fn ($counts) => (int) $counts[$this->alfa->organization->id] === 1)
            ->assertViewHas('activeRuns', fn ($counts) => (int) $counts[$this->beta->organization->id] === 1);
    }

    public function test_settings_respect_what_each_side_may_change(): void
    {
        $this->actingAs($this->alfa->admin);
        $slug = $this->alfa->organization->slug;

        Livewire::test(Settings::class)
            ->set('name', 'Alfa nově')->set('timezone', 'Europe/London')->set('brandColor', 'red; background:url(x)')
            ->call('save')->assertHasErrors('brandColor')
            ->set('brandColor', '#00aa00')->call('save')->assertHasNoErrors();

        $organization = $this->alfa->organization->refresh();
        $this->assertSame(['Alfa nově', 'Europe/London', '#00aa00', $slug], [$organization->name, $organization->timezone, $organization->brand_color, $organization->slug]);
        $this->assertSame('Beta s.r.o.', $this->beta->organization->refresh()->name);
    }

    public function test_a_logo_is_a_small_raster_image_shown_publicly(): void
    {
        Storage::fake('tmp-for-tests');
        $this->actingAs($this->alfa->admin);

        Livewire::test(Settings::class)
            ->set('logo', UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'))
            ->call('save')->assertHasErrors('logo');
        Livewire::test(Settings::class)
            ->set('logo', UploadedFile::fake()->image('logo.png', 120, 40))->call('save')->assertHasNoErrors();

        auth()->logout();
        $this->get(route('organization.logo', $this->alfa->organization))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get(route('queue.public', $this->alfa->queue->public_id))->assertSee(route('organization.logo', $this->alfa->organization));
        $this->get(route('organization.logo', $this->beta->organization))->assertNotFound();
    }

    public function test_suspension_stops_operation_without_losing_anything(): void
    {
        $a = $this->alfa;
        $second = ServicePoint::factory()->staffed()->for($a->queue)->create();
        $this->joinTo($a->session);
        $this->joinTo($a->session);
        $serving = (new StartServingEntry)((new CallNextEntry)($a->session, $a->owner, $a->point), $a->owner);
        $called = (new CallNextEntry)($a->session, $a->owner, $second);
        $waiting = $a->session->entries()->where('status', QueueEntryStatus::Waiting)->sole();

        $this->actingAs($this->platform);
        Livewire::test(OrganizationDetail::class, ['organization' => $a->organization])->call('suspend', 'Žádost organizace');

        $this->assertSame(OrganizationStatus::Suspended, $a->organization->refresh()->status);
        $this->assertSame(QueueSessionStatus::Paused, $a->session->refresh()->status);
        $this->assertSame(QueueEntryStatus::Completed, $serving->refresh()->status);
        $this->assertSame(QueueEntryStatus::Cancelled, $called->refresh()->status);
        $this->assertSame(QueueEntryStatus::Waiting, $waiting->refresh()->status);
        $this->assertSame('Provoz organizace byl pozastaven.', $called->statusChanges()->latest('id')->value('reason'));
        $this->assertSame(3, $a->session->entries()->count());

        // Members lose access, visitors are told, nothing new happens.
        foreach ([$a->admin, $a->owner, $a->worker] as $member) {
            $this->actingAs($member)->get(route('queue.show', $a->queue))->assertNotFound();
        }

        auth()->logout();
        $this->get(route('queue.public', $a->queue->public_id))->assertOk()->assertSee('dočasně pozastavený');
        Livewire::test(QueueTicket::class, ['virtualQueue' => $a->queue])->call('join')->assertHasErrors('join');

        foreach ([
            fn () => (new JoinQueue)($a->session),
            fn () => (new ResumeQueueSession)($a->session),
            fn () => (new CallNextEntry)($a->session, $a->owner),
        ] as $operation) {
            try {
                $operation();
                $this->fail('A suspended organization kept operating.');
            } catch (QueueDomainException) {
            }
        }

        // The other organization is untouched.
        $this->assertSame(QueueSessionStatus::Open, $this->beta->session->refresh()->status);
        $this->actingAs($this->beta->admin)->get(route('queue.show', $this->beta->queue))->assertOk();

        app(ChangeOrganizationStatus::class)($a->organization, OrganizationStatus::Active, $this->platform, 'x');
        $this->actingAs($a->admin)->get(route('queue.show', $a->queue))->assertOk();
        (new ResumeQueueSession)($a->session);
        $this->assertSame(QueueSessionStatus::Open, $a->session->refresh()->status);
    }

    public function test_an_open_operator_page_stops_working_when_the_organization_is_suspended(): void
    {
        $this->actingAs($this->alfa->owner);
        $console = Livewire::test(Show::class, ['virtualQueue' => $this->alfa->queue]);

        app(ChangeOrganizationStatus::class)($this->alfa->organization, OrganizationStatus::Suspended, $this->platform, 'x');

        $console->call('resumeSession')->assertForbidden();
        $this->assertSame(QueueSessionStatus::Paused, $this->alfa->session->refresh()->status);
    }

    public function test_archiving_closes_runs_and_cancels_waiting_tickets_but_keeps_history(): void
    {
        $this->actingAs($this->platform);

        Livewire::test(OrganizationDetail::class, ['organization' => $this->alfa->organization])->call('archive', 'Konec pilotního provozu');

        $this->assertSame(QueueSessionStatus::Closed, $this->alfa->session->refresh()->status);
        $this->assertSame(QueueEntryStatus::Cancelled, $this->alfa->session->entries()->sole()->status);
        $this->assertSame(1, VirtualQueue::query()->inOrganization($this->alfa->organization->id)->count());
        auth()->logout();
        $this->get(route('queue.public', $this->alfa->queue->public_id))->assertOk()->assertSee('byl ukončen');
    }

    public function test_an_ended_pilot_suspends_itself_by_cron(): void
    {
        $this->alfa->organization->update(['pilot_ends_at' => now()->addDay()]);
        $this->travel(2)->days();

        $this->artisan('noq:sync-schedules')->assertSuccessful();

        $this->assertSame(OrganizationStatus::Suspended, $this->alfa->organization->refresh()->status);
        $this->assertSame(QueueSessionStatus::Paused, $this->alfa->session->refresh()->status);
        $this->assertSame(QueueSessionStatus::Open, $this->beta->session->refresh()->status);
        $this->assertTrue(AuditLog::query()->where('actor_name', 'Systém')->where('action', AuditAction::OrganizationSuspended)->exists());

        $this->expectExceptionMessage('Pilotní provoz už skončil');
        app(ChangeOrganizationStatus::class)($this->alfa->organization, OrganizationStatus::Active, $this->platform, 'x');
    }

    public function test_an_ended_pilot_stops_on_the_first_visit_without_cron(): void
    {
        $this->alfa->organization->update(['pilot_ends_at' => now()->subMinute()]);

        $this->get(route('queue.public', $this->alfa->queue->public_id))->assertSee('pozastavený');

        $this->assertSame(OrganizationStatus::Suspended, $this->alfa->organization->refresh()->status);
    }

    public function test_scheduled_work_skips_stopped_organizations(): void
    {
        foreach ([$this->alfa, $this->beta] as $tenant) {
            $tenant->queue->update(['auto_session' => true, 'operation_mode' => 'one_time', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
            $tenant->session->update(['status' => QueueSessionStatus::Closed, 'closed_at' => now()->subDay(), 'opened_at' => now()->subDay()]);
            $tenant->session->delete();
        }

        $this->alfa->organization->forceFill(['status' => OrganizationStatus::Suspended])->save();

        $this->artisan('noq:sync-schedules')->assertSuccessful();

        $this->assertSame(0, $this->alfa->queue->sessions()->count());
        $this->assertSame(1, $this->beta->queue->sessions()->count());

        $this->expectException(QueueDomainException::class);
        (new OpenQueueSession)($this->alfa->queue->fresh(), null);
    }

    public function test_entering_an_organization_is_visible_and_recorded_there(): void
    {
        $this->actingAs($this->platform);
        $this->get(route('queue.show', $this->alfa->queue))->assertNotFound();

        Livewire::test(OrganizationDetail::class, ['organization' => $this->alfa->organization])
            ->call('enter', 'Řešení technické závady')->assertRedirect(route('dashboard'));

        $this->get(route('dashboard'))
            ->assertSee('správce platformy')->assertSee('Ukončit podporu')->assertSee('Fronta Alfa')->assertDontSee('Fronta Beta');
        $this->get(route('queue.show', $this->alfa->queue))->assertOk();
        $this->get(route('queue.show', $this->beta->queue))->assertNotFound();

        Livewire::test(Show::class, ['virtualQueue' => $this->alfa->queue])->call('pauseSession', 'Technická závada');
        $record = AuditLog::query()->where('action', AuditAction::RunPaused)->sole();
        $this->assertSame('Platform Boss (správce platformy)', $record->actor_name);

        $this->post(route('platform.support.exit'))->assertRedirect(route('platform.index'));
        $this->get(route('queue.show', $this->alfa->queue))->assertNotFound();

        // The organization's own admins can read who was there and why.
        $this->actingAs($this->alfa->admin);
        Livewire::test(AuditTrail::class)
            ->assertSee('Vstup správce platformy')->assertSee('Řešení technické závady')->assertSee('Odchod správce platformy');
    }
}
