<?php

namespace Tests\Feature\Tenancy;

use App\Enums\AuditAction;
use App\Enums\OrganizationRole;
use App\Enums\QueueEntryStatus;
use App\Enums\QueueSessionStatus;
use App\Enums\Role;
use App\Livewire\Dashboard\QueueOverviewTable;
use App\Livewire\Organization\Member;
use App\Livewire\Organization\Members;
use App\Livewire\Organization\Settings;
use App\Livewire\Platform\AuditTrail as PlatformAuditTrail;
use App\Livewire\Platform\OrganizationDetail;
use App\Livewire\Platform\Overview;
use App\Livewire\Public\QueueTicket;
use App\Livewire\Queue\Lifecycle;
use App\Livewire\Queue\ServicePoints;
use App\Livewire\Queue\SessionEntries;
use App\Livewire\Queue\SessionHistory;
use App\Livewire\Queue\Settings as QueueSettings;
use App\Livewire\Queue\Show;
use App\Livewire\Queue\TeamAccess;
use App\Livewire\Users\AuditTrail;
use App\Livewire\Users\Edit;
use App\Livewire\Users\Index;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\VirtualQueue;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use LogicException;

class IsolationTest extends TenancyTestCase
{
    public function test_no_page_of_another_organization_can_be_opened_by_changing_the_address(): void
    {
        $a = $this->alfa;

        foreach ([$this->beta->admin, $this->beta->owner, $this->beta->worker, $this->platform] as $intruder) {
            $this->actingAs($intruder);

            foreach ([
                route('queue.show', $a->queue),
                route('queue.settings', $a->queue),
                route('queue.service-points', $a->queue),
                route('queue.access', $a->queue),
                route('queue.sessions', $a->queue),
                route('queue.session', [$a->queue, $a->session]),
            ] as $url) {
                $this->get($url)->assertNotFound();
            }
        }

        // A run of Alfa addressed through a queue Beta may open.
        $this->actingAs($this->beta->owner)->get(route('queue.session', [$this->beta->queue, $a->session]))->assertNotFound();
        $this->actingAs($this->beta->admin)->get(route('organization.member', $a->worker))->assertNotFound();
    }

    public function test_queue_components_refuse_foreign_objects(): void
    {
        $this->actingAs($this->beta->admin);
        $a = $this->alfa;

        foreach ([Show::class, QueueSettings::class, ServicePoints::class, TeamAccess::class, SessionHistory::class, Lifecycle::class] as $component) {
            Livewire::test($component, ['virtualQueue' => $a->queue])->assertStatus(404);
        }

        Livewire::test(SessionEntries::class, ['session' => $a->session])->assertStatus(404);

        $entryId = $a->session->entries()->sole()->id;

        // A fresh component of an own queue, given identifiers of the foreign one.
        foreach (['startServing', 'completeEntry', 'cancelEntry', 'noShowEntry'] as $action) {
            Livewire::test(Show::class, ['virtualQueue' => $this->beta->queue])->call($action, $entryId, 'x')->assertStatus(404);
        }

        $this->assertSame(QueueEntryStatus::Waiting, $a->session->entries()->sole()->status);

        foreach (['activate', 'deactivate', 'archive', 'delete', 'restore', 'edit'] as $action) {
            Livewire::test(ServicePoints::class, ['virtualQueue' => $this->beta->queue])->call($action, $a->point->id, 'x')->assertStatus(404);
        }

        $this->assertTrue($a->point->refresh()->is_active);
        $this->assertModelExists($a->point);

        Livewire::test(TeamAccess::class, ['virtualQueue' => $this->beta->queue])->call('revoke', $a->assignment->id, 'x')->assertStatus(404);
        $this->assertModelExists($a->assignment);
    }

    public function test_the_dashboard_shows_and_changes_only_its_own_organization(): void
    {
        $this->actingAs($this->beta->admin);

        Livewire::test(QueueOverviewTable::class)
            ->assertSee('Fronta Beta')->assertDontSee('Fronta Alfa')
            ->set('search', 'Alfa')->assertDontSee('Fronta Alfa');

        foreach ([
            ['openSession', $this->alfa->queue->id],
            ['pauseSession', $this->alfa->session->id],
            ['closeSession', $this->alfa->session->id],
        ] as [$action, $id]) {
            Livewire::test(QueueOverviewTable::class)->call($action, $id, 'x')->assertStatus(404);
        }

        $this->assertSame(QueueSessionStatus::Open, $this->alfa->session->refresh()->status);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(QueueOverviewTable::class)->set('organizationId', $this->alfa->organization->id);
    }

    public function test_a_component_loaded_by_one_person_is_useless_to_another(): void
    {
        // The same snapshot replayed under another session must not work.
        $a = $this->alfa;
        $this->actingAs($a->admin);

        $components = [
            [Livewire::test(QueueOverviewTable::class), 403],
            [Livewire::test(Members::class), 404],
            [Livewire::test(Member::class, ['user' => $a->worker]), 404],
            [Livewire::test(Settings::class), 404],
            [Livewire::test(AuditTrail::class), 404],
            [Livewire::test(Show::class, ['virtualQueue' => $a->queue]), 404],
        ];

        $this->actingAs($this->beta->admin);

        foreach ($components as [$component, $status]) {
            $component->call('$refresh')->assertStatus($status);
        }
    }

    public function test_the_organization_context_cannot_be_forged(): void
    {
        $this->actingAs($this->beta->admin);

        session(['noq.organization' => $this->alfa->organization->id, 'noq.support_organization' => $this->alfa->organization->id]);

        Livewire::test(QueueOverviewTable::class)->assertSee('Fronta Beta')->assertDontSee('Fronta Alfa');
        Livewire::test(Members::class)->assertSee('worker@beta.test')->assertDontSee('worker@alfa.test');
        $this->post(route('organization.switch', $this->alfa->organization))->assertNotFound();
        $this->get(route('queue.show', $this->alfa->queue))->assertNotFound();
    }

    public function test_without_an_organization_there_is_no_data_rather_than_all_of_it(): void
    {
        $loner = User::factory()->withoutOrganization()->create();

        foreach ([$loner, $this->platform] as $user) {
            $this->actingAs($user);

            Livewire::test(QueueOverviewTable::class)
                ->assertSee('Nemáte přístup k žádné aktivní organizaci')
                ->assertDontSee('Fronta Alfa')->assertDontSee('Fronta Beta');
            $this->assertSame(0, VirtualQueue::query()->inOrganization(null)->count());
            $this->get(route('organization.members'))->assertForbidden();
            $this->get(route('audit.index'))->assertForbidden();
        }
    }

    public function test_members_and_audit_records_stay_in_their_organization(): void
    {
        AuditLog::record($this->alfa->admin, AuditAction::QueueDeleted, 'Tajná fronta Alfy', 'x', $this->alfa->organization->id);
        $this->actingAs($this->beta->admin);

        Livewire::test(Members::class)
            ->assertSee('worker@beta.test')->assertDontSee('worker@alfa.test')
            ->set('search', 'alfa')->assertDontSee('worker@alfa.test');
        Livewire::test(AuditTrail::class)->assertDontSee('Tajná fronta Alfy');
        $this->get(route('audit.index'))->assertDontSee('Tajná fronta Alfy');

        Livewire::test(Member::class, ['user' => $this->alfa->worker])->assertStatus(404);

        Livewire::test(Member::class, ['user' => $this->beta->worker])
            ->set('queueId', $this->alfa->queue->id)->set('queueRole', Role::QueueSupervisor->value)
            ->call('assignRole')->assertStatus(404);
        Livewire::test(Member::class, ['user' => $this->beta->worker])
            ->call('revokeRole', $this->alfa->assignment->id, 'x')->assertStatus(404);
        $this->assertModelExists($this->alfa->assignment);
        $this->assertSame(1, $this->beta->worker->roleAssignments()->count());

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(Member::class, ['user' => $this->beta->worker])->set('userId', $this->alfa->worker->id);
    }

    public function test_outsiders_can_neither_be_staffed_nor_made_owners(): void
    {
        $this->actingAs($this->alfa->admin);
        $outsider = $this->beta->worker;

        Livewire::test(TeamAccess::class, ['virtualQueue' => $this->alfa->queue])
            ->set('email', $outsider->email)->set('role', Role::QueueSupervisor->value)->call('assign')
            ->assertHasErrors('email')->assertSee('Člen organizace s tímto e-mailem neexistuje.');
        Livewire::test(ServicePoints::class, ['virtualQueue' => $this->alfa->queue])
            ->set("workerEmails.{$this->alfa->point->id}", $outsider->email)
            ->call('addWorker', $this->alfa->point->id)
            ->assertHasErrors("workerEmails.{$this->alfa->point->id}");
        Livewire::test(Lifecycle::class, ['virtualQueue' => $this->alfa->queue])
            ->set('ownerEmail', $outsider->email)->call('transferOwnership', 'x')->assertHasErrors('ownerEmail');

        $this->assertSame($this->alfa->owner->id, $this->alfa->queue->refresh()->user_id);
        $this->assertSame(1, $outsider->roleAssignments()->count());
    }

    public function test_leftover_rows_grant_nothing_without_membership(): void
    {
        // Even if the data were inconsistent, membership decides.
        $this->alfa->owner->memberships()->delete();
        $this->alfa->worker->memberships()->delete();

        foreach ([$this->alfa->owner, $this->alfa->worker] as $user) {
            $this->assertFalse($user->canViewQueue($this->alfa->queue));
            $this->assertSame([], $user->operableServicePointIdsFor($this->alfa->queue));
            $this->actingAs($user)->get(route('queue.show', $this->alfa->queue))->assertNotFound();
        }
    }

    public function test_organization_admins_cannot_reach_the_platform(): void
    {
        $this->actingAs($this->alfa->admin);

        foreach (['platform.index', 'platform.audit', 'users.index'] as $route) {
            $this->get(route($route))->assertForbidden();
        }

        $this->get(route('platform.organization', $this->alfa->organization))->assertForbidden();
        $this->get(route('users.edit', $this->alfa->worker))->assertForbidden();

        Livewire::test(Overview::class)->assertForbidden();
        Livewire::test(OrganizationDetail::class, ['organization' => $this->alfa->organization])->assertForbidden();
        Livewire::test(PlatformAuditTrail::class)->assertForbidden();
        Livewire::test(Index::class)->assertForbidden();
        Livewire::test(Edit::class, ['user' => $this->alfa->admin])->assertForbidden();
    }

    public function test_the_admin_address_leads_platform_administrators_to_the_panel(): void
    {
        $this->get('/admin')->assertRedirect(route('login'));
        $this->actingAs($this->alfa->admin)->get('/admin')->assertForbidden();
        $this->actingAs($this->platform)->get('/admin')->assertRedirect('/platform');
    }

    public function test_plain_members_cannot_administer_their_organization(): void
    {
        $this->actingAs($this->alfa->owner);

        foreach (['organization.members', 'organization.settings', 'audit.index'] as $route) {
            $this->get(route($route))->assertForbidden();
        }

        Livewire::test(Members::class)->assertForbidden();
        Livewire::test(Settings::class)->assertForbidden();
        Livewire::test(AuditTrail::class)->assertForbidden();
        Livewire::test(Member::class, ['user' => $this->alfa->worker])->assertForbidden();
        // The owner runs their queue but cannot mint supervisors.
        Livewire::test(TeamAccess::class, ['virtualQueue' => $this->alfa->queue])
            ->set('email', $this->alfa->worker->email)->set('role', Role::QueueSupervisor->value)->call('assign')
            ->assertForbidden();
    }

    public function test_an_admin_demoted_mid_session_loses_the_open_pages(): void
    {
        $this->actingAs($this->alfa->admin);
        $members = Livewire::test(Members::class)->set('name', 'X')->set('email', 'x@alfa.test');

        $this->alfa->admin->memberships()->update(['role' => OrganizationRole::Member]);

        $members->call('add')->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'x@alfa.test']);
    }

    public function test_a_queue_cannot_be_moved_between_organizations(): void
    {
        $this->expectException(LogicException::class);

        $this->alfa->queue->update(['organization_id' => $this->beta->organization->id]);
    }

    public function test_public_pages_show_only_what_is_meant_to_be_public(): void
    {
        $this->alfa->organization->update([
            'contact_email' => 'interni@alfa.test', 'contact_name' => 'Interní Kontakt', 'brand_color' => '#112233',
        ]);

        $this->get(route('queue.public', $this->alfa->queue->public_id))
            ->assertOk()
            ->assertSee('Alfa s.r.o.')
            ->assertDontSee('interni@alfa.test')->assertDontSee('Interní Kontakt')
            ->assertDontSee('worker@alfa.test')->assertDontSee('Beta s.r.o.')->assertDontSee('Fronta Beta');

        // Another visitor's ticket is not part of the page.
        Livewire::test(QueueTicket::class, ['virtualQueue' => $this->alfa->queue])->assertViewHas('entry', null);
        $this->get(route('organization.logo', $this->alfa->organization))->assertNotFound();
    }

    public function test_one_queues_join_limit_does_not_affect_another_organization(): void
    {
        for ($i = 0; $i < config('noq.rate_limits.join_per_address'); $i++) {
            RateLimiter::hit("noq:join:{$this->alfa->queue->id}:address:127.0.0.1", 60);
        }

        Livewire::test(QueueTicket::class, ['virtualQueue' => $this->alfa->queue])->call('join')->assertHasErrors('join');
        Livewire::test(QueueTicket::class, ['virtualQueue' => $this->beta->queue])->call('join')->assertHasNoErrors();

        $this->assertSame(1, $this->alfa->session->entries()->count());
        $this->assertSame(2, $this->beta->session->entries()->count());
    }
}
