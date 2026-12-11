<?php

namespace Tests\Feature\Tenancy;

use App\Actions\Access\AssignRole;
use App\Actions\Organizations\Memberships;
use App\Actions\Users\AccountLinks;
use App\Enums\AccountLinkPurpose;
use App\Enums\AuditAction;
use App\Enums\OrganizationRole;
use App\Enums\Role;
use App\Exceptions\Queue\QueueDomainException;
use App\Exceptions\UserAdministrationException;
use App\Livewire\Dashboard\QueueOverviewTable;
use App\Livewire\Organization\Member;
use App\Livewire\Organization\Members;
use App\Models\AuditLog;
use App\Models\ServicePoint;
use App\Models\User;
use App\Notifications\AccountLinkNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;

class MembershipTest extends TenancyTestCase
{
    private function memberships(): Memberships
    {
        return app(Memberships::class);
    }

    private function noMail(): void
    {
        config(['noq.instance' => 'production', 'mail.default' => 'log']);
    }

    /**
     * @param  callable(): mixed  $operation
     */
    private function assertRefused(callable $operation): void
    {
        try {
            $operation();
            $this->fail('The operation was allowed.');
        } catch (UserAdministrationException|QueueDomainException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
    }

    public function test_adding_a_new_person_creates_one_invited_account_in_this_organization_only(): void
    {
        Notification::fake();
        $this->actingAs($this->alfa->admin);

        Livewire::test(Members::class)
            ->set('name', 'Nová Osoba')->set('email', 'Nova@Example.test')->call('add')->assertHasNoErrors();

        $user = User::query()->where('email', 'nova@example.test')->sole();
        $this->assertTrue($user->activation_pending);
        $this->assertSame([$this->alfa->organization->id], $user->memberships()->pluck('organization_id')->all());
        $this->assertSame('Alfa s.r.o.', Notification::sent($user, AccountLinkNotification::class)->sole()->organizationName);
    }

    public function test_an_existing_verified_account_is_reused_with_independent_permissions(): void
    {
        Notification::fake();
        $person = $this->alfa->admin;
        $accounts = User::query()->count();

        $this->actingAs($this->beta->admin);
        $this->memberships()->add($this->beta->organization, 'Jiné jméno', $person->email, OrganizationRole::Member, $this->beta->admin);

        $this->assertSame($accounts, User::query()->count());
        $this->assertSame('Alfa admin', $person->refresh()->name);
        $this->assertTrue($person->administersOrganization($this->alfa->organization->id));
        $this->assertFalse($person->administersOrganization($this->beta->organization->id));
        $this->assertFalse($person->canViewQueue($this->beta->queue));
        Notification::assertNothingSent();

        $this->assertRefused(fn () => $this->memberships()->add($this->beta->organization, 'x', $person->email, OrganizationRole::Member, $this->beta->admin));
    }

    public function test_a_member_of_two_organizations_switches_between_them(): void
    {
        $person = $this->alfa->admin;
        $this->memberships()->add($this->beta->organization, 'x', $person->email, OrganizationRole::Member, $this->platform);
        $this->actingAs($person);

        $this->get(route('dashboard'))->assertSee('Přepnout organizaci')->assertSee('Fronta Alfa')->assertDontSee('Fronta Beta');
        $alfaPage = Livewire::test(QueueOverviewTable::class);

        $this->post(route('organization.switch', $this->beta->organization))->assertRedirect(route('dashboard'));

        // Only a member there: no administration, and not even the queue of others.
        $this->get(route('organization.members'))->assertForbidden();
        Livewire::test(QueueOverviewTable::class)->assertDontSee('Fronta Alfa')->assertDontSee('Fronta Beta');

        // The page loaded before the switch keeps working in the organization it shows.
        $alfaPage->set('name', 'Založeno ze staré záložky')->call('createQueue');
        $this->assertDatabaseHas('virtual_queues', ['name' => 'Založeno ze staré záložky', 'organization_id' => $this->alfa->organization->id]);
    }

    public function test_a_single_organization_needs_no_switcher(): void
    {
        $this->actingAs($this->alfa->admin)->get(route('dashboard'))
            ->assertSee('Alfa s.r.o.')->assertDontSee('Přepnout organizaci');
    }

    public function test_an_unverified_account_of_another_organization_cannot_be_pulled_in_by_an_organization_admin(): void
    {
        // Created by Alfa with a handed-over link: Alfa's admin may know the password.
        $this->alfa->worker->forceFill(['email_verified_at' => null])->save();

        $this->assertRefused(fn () => $this->memberships()->add($this->beta->organization, 'x', $this->alfa->worker->email, OrganizationRole::Admin, $this->beta->admin));
        $this->assertSame(1, $this->alfa->worker->memberships()->count());

        $this->memberships()->add($this->beta->organization, 'x', $this->alfa->worker->email, OrganizationRole::Member, $this->platform);
        $this->assertSame(2, $this->alfa->worker->memberships()->count());
    }

    public function test_a_link_seen_by_one_organization_dies_when_the_account_joins_another(): void
    {
        $this->noMail();
        [$person, $delivery] = $this->memberships()->add($this->alfa->organization, 'P', 'p@example.test', OrganizationRole::Member, $this->alfa->admin);
        $seen = basename((string) $delivery->url);
        $this->assertNotSame('', $seen);

        [, $second] = $this->memberships()->add($this->beta->organization, 'P', 'p@example.test', OrganizationRole::Member, $this->beta->admin);

        $this->assertNull($second->url, 'A shared account must not be handed to an organization admin.');
        $this->assertNull(app(AccountLinks::class)->use($person->id, AccountLinkPurpose::Invitation, $seen, Str::random(24)));
        $this->assertTrue($person->refresh()->activation_pending);
    }

    public function test_an_organization_admin_gets_no_power_over_a_shared_account(): void
    {
        Notification::fake();
        $shared = $this->alfa->worker;
        $this->memberships()->add($this->beta->organization, 'x', $shared->email, OrganizationRole::Member, $this->platform);
        $hash = $shared->password;

        $this->assertRefused(fn () => $this->memberships()->forcePasswordReset($this->beta->organization, $shared, $this->beta->admin));
        $this->assertSame($hash, $shared->refresh()->password);

        $shared->forceFill(['activation_pending' => true])->save();
        $this->assertRefused(fn () => $this->memberships()->handOverInvitation($this->beta->organization, $shared, $this->beta->admin));
        $this->assertRefused(fn () => $this->memberships()->revokeInvitation($this->beta->organization, $shared, $this->beta->admin, 'x'));
        $this->assertSame(0, DB::table('invitation_tokens')->count());

        $this->actingAs($this->beta->admin);
        Livewire::test(Member::class, ['user' => $shared])
            ->assertSee('spravuje správce platformy')
            ->assertDontSee('Alfa s.r.o.')
            ->set('currentPassword', 'password')->call('handOverInvitation')
            ->assertDispatched('toast', variant: 'error')->assertViewHas('handOverUrl', null);
    }

    public function test_an_organization_admin_cannot_take_over_a_platform_administrator(): void
    {
        $this->memberships()->add($this->alfa->organization, 'x', $this->platform->email, OrganizationRole::Member, $this->platform);

        $this->assertRefused(fn () => $this->memberships()->forcePasswordReset($this->alfa->organization, $this->platform, $this->alfa->admin));
        $this->assertFalse($this->platform->refresh()->password_reset_required);
    }

    public function test_the_admin_of_the_only_organization_of_an_account_manages_its_password(): void
    {
        Notification::fake();
        $this->actingAs($this->alfa->admin);

        Livewire::test(Member::class, ['user' => $this->alfa->worker])
            ->call('forcePasswordReset')->assertHasErrors('currentPassword')
            ->set('currentPassword', 'password')->call('forcePasswordReset')->assertHasNoErrors();

        $this->assertTrue($this->alfa->worker->refresh()->password_reset_required);
        Notification::assertSentTo($this->alfa->worker, AccountLinkNotification::class);
    }

    public function test_removing_a_member_keeps_the_account_and_its_other_organizations(): void
    {
        $person = $this->alfa->owner;
        $this->memberships()->add($this->beta->organization, 'x', $person->email, OrganizationRole::Member, $this->platform);
        $point = ServicePoint::factory()->for($this->beta->queue)->create();
        (new AssignRole)($this->beta->queue, $person, Role::ServicePointWorker, $point->id);

        $this->actingAs($this->alfa->admin);
        Livewire::test(Member::class, ['user' => $person])
            ->call('removeMember', 'Ukončení spolupráce')->assertRedirect(route('organization.members'));

        $this->assertModelExists($person);
        $this->assertSame([$this->beta->organization->id], $person->memberships()->pluck('organization_id')->all());
        $this->assertSame(1, $person->roleAssignments()->count());
        // The queue stays in the organization, with an owner who is in it.
        $this->assertSame($this->alfa->admin->id, $this->alfa->queue->refresh()->user_id);
        $this->assertTrue(AuditLog::query()->where('organization_id', $this->alfa->organization->id)->where('action', AuditAction::MemberRemoved)->exists());
        $this->assertFalse(AuditLog::query()->where('organization_id', $this->beta->organization->id)->where('action', AuditAction::MemberRemoved)->exists());
    }

    public function test_the_last_working_admin_stays(): void
    {
        $organization = $this->alfa->organization;

        $this->assertRefused(fn () => $this->memberships()->remove($organization, $this->alfa->admin, $this->platform, 'x'));
        $this->assertRefused(fn () => $this->memberships()->changeRole($organization, $this->alfa->admin, OrganizationRole::Member, $this->platform));
        $this->assertRefused(fn () => $this->memberships()->remove($organization, $this->alfa->admin, $this->alfa->admin, 'x'));

        $this->memberships()->changeRole($organization, $this->alfa->owner, OrganizationRole::Admin, $this->alfa->admin);
        $this->memberships()->remove($organization, $this->alfa->admin, $this->alfa->owner, 'x');
        $this->assertSame(0, $this->alfa->admin->memberships()->count());
    }

    public function test_one_counter_per_person_applies_within_each_organization_separately(): void
    {
        $person = $this->alfa->worker;
        $this->memberships()->add($this->beta->organization, 'x', $person->email, OrganizationRole::Member, $this->platform);
        $point = ServicePoint::factory()->for($this->beta->queue)->create();

        // Already at a counter in Alfa, which Beta neither knows nor cares about.
        (new AssignRole)($this->beta->queue, $person, Role::ServicePointWorker, $point->id);

        $another = ServicePoint::factory()->for($this->beta->queue)->create();
        $this->assertRefused(fn () => (new AssignRole)($this->beta->queue, $person, Role::ServicePointWorker, $another->id));
    }

    public function test_roles_cannot_be_granted_to_non_members(): void
    {
        $this->assertRefused(fn () => (new AssignRole)($this->alfa->queue, $this->beta->worker, Role::QueueSupervisor, null));
    }

    public function test_the_command_line_needs_to_know_which_organization(): void
    {
        $this->artisan('noq:create-user', ['email' => 'c@example.test', 'name' => 'C'])->assertFailed();
        $this->assertDatabaseMissing('users', ['email' => 'c@example.test']);

        $this->artisan('noq:create-user', ['email' => 'c@example.test', 'name' => 'C', '--organization' => 'beta', '--admin' => true])->assertSuccessful();

        $user = User::query()->where('email', 'c@example.test')->sole();
        $this->assertTrue($user->administersOrganization($this->beta->organization->id));
        $this->assertSame(1, $user->memberships()->count());
    }
}
