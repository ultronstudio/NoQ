<?php

namespace Tests\Feature\Users;

use App\Actions\Users\UserAdministration;
use App\Enums\AccountMailStatus;
use App\Enums\Role;
use App\Exceptions\UserAdministrationException;
use App\Livewire\Account\ChangePassword;
use App\Livewire\Auth\Login;
use App\Livewire\Users\Edit;
use App\Livewire\Users\Index;
use App\Models\QueueSession;
use App\Models\ServicePoint;
use App\Models\User;
use App\Models\VirtualQueue;
use App\Notifications\AccountLinkNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class UserAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_super_admin' => true]);
        // Login and first setup depend on a completed installation.
        DB::table('installation_state')->update(['completed_at' => now()]);
    }

    public function test_an_admin_invites_an_account_without_knowing_its_password(): void
    {
        Notification::fake();
        $this->actingAs($this->admin);

        $component = Livewire::test(Index::class)
            ->set('name', 'Jan Učitel')
            ->set('email', 'UCITEL@Example.test')
            ->call('create')
            ->assertHasNoErrors();

        $user = User::query()->where('email', 'ucitel@example.test')->sole();

        $this->assertTrue($user->activation_pending);
        $this->assertFalse($user->is_super_admin);
        // Delivered by e-mail, so the administrator gets neither a password nor the link.
        $this->assertNull($component->viewData('created')['url']);
        $this->assertSame(AccountMailStatus::Sent, $component->viewData('created')['status']);
        Notification::assertSentTo($user, AccountLinkNotification::class);
    }

    public function test_a_duplicate_email_is_rejected_regardless_of_case(): void
    {
        $this->actingAs($this->admin);
        User::factory()->create(['email' => 'jana@example.test']);

        Livewire::test(Index::class)->set('name', 'J')->set('email', 'JANA@example.test')->call('create')->assertHasErrors('email');
    }

    public function test_the_directory_can_be_searched_and_filtered(): void
    {
        User::factory()->create(['name' => 'Karel Hledaný', 'email' => 'hledany@example.test']);
        User::factory()->create(['name' => 'Eva Neaktivní', 'email' => 'eva@example.test', 'deactivated_at' => now()]);
        $this->actingAs($this->admin);

        Livewire::test(Index::class)
            ->set('search', 'karel')->assertSee('Karel Hledaný')->assertDontSee('Eva Neaktivní')
            ->set('search', '')->set('status', 'inactive')->assertSee('Eva Neaktivní')->assertDontSee('Karel Hledaný')
            ->set('status', 'all')->set('type', 'super_admin')->assertViewHas('users', fn ($users) => $users->total() === 1);
    }

    public function test_non_admins_cannot_use_the_components(): void
    {
        $owner = User::factory()->create();
        VirtualQueue::factory()->for($owner)->create();
        $this->actingAs($owner);

        Livewire::test(Index::class)->assertForbidden();
        Livewire::test(Edit::class, ['user' => $this->admin])->assertForbidden();
        $this->get(route('users.edit', $this->admin))->assertForbidden();
    }

    public function test_an_admin_demoted_mid_session_loses_the_actions(): void
    {
        User::factory()->create(['is_super_admin' => true]);
        $target = User::factory()->create();
        $this->actingAs($this->admin);
        $component = Livewire::test(Edit::class, ['user' => $target]);

        $this->admin->forceFill(['is_super_admin' => false])->save();

        $component->call('deactivate', 'x')->assertForbidden();
        $this->assertTrue($target->refresh()->isActive());
    }

    public function test_the_target_user_id_is_locked(): void
    {
        $this->actingAs($this->admin);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(Edit::class, ['user' => User::factory()->create()])->set('userId', $this->admin->id);
    }

    public function test_granting_super_admin_requires_the_actors_password(): void
    {
        $target = User::factory()->create();
        $this->actingAs($this->admin);

        Livewire::test(Edit::class, ['user' => $target])
            ->call('grantSuperAdmin')->assertHasErrors('currentPassword')
            ->set('currentPassword', 'wrong')->call('grantSuperAdmin')->assertHasErrors('currentPassword');
        $this->assertFalse($target->refresh()->is_super_admin);

        Livewire::test(Edit::class, ['user' => $target])
            ->set('currentPassword', 'password')->call('grantSuperAdmin')->assertHasNoErrors()
            ->assertSet('currentPassword', '');
        $this->assertTrue($target->refresh()->is_super_admin);
    }

    public function test_the_last_active_super_admin_is_protected(): void
    {
        User::factory()->create(['is_super_admin' => true, 'deactivated_at' => now()]);
        $users = app(UserAdministration::class);

        foreach ([
            fn () => $users->deactivate($this->admin, null),
            fn () => $users->delete($this->admin, null),
            fn () => $users->setSuperAdmin($this->admin, false, null),
        ] as $operation) {
            try {
                $operation();
                $this->fail('The last super admin was removed.');
            } catch (UserAdministrationException) {
            }
        }

        $this->assertTrue($this->admin->refresh()->isActive());
        $this->assertTrue($this->admin->is_super_admin);
    }

    public function test_admins_cannot_remove_their_own_access(): void
    {
        User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($this->admin);

        Livewire::test(Edit::class, ['user' => $this->admin])
            ->call('deactivate', 'x')->assertDispatched('toast', variant: 'error')
            ->set('currentPassword', 'password')->call('revokeSuperAdmin', 'x')->assertDispatched('toast', variant: 'error')
            ->call('resetPassword')->assertForbidden();

        $this->assertTrue($this->admin->refresh()->isActive());
    }

    public function test_accounts_with_history_cannot_be_deleted(): void
    {
        $operator = User::factory()->create();
        QueueSession::factory()->closed()->create(['opened_by_user_id' => $operator->id]);
        $unused = User::factory()->create();
        $this->actingAs($this->admin);

        Livewire::test(Edit::class, ['user' => $operator])->call('delete', 'x')->assertDispatched('toast', variant: 'error');
        $this->assertModelExists($operator);

        Livewire::test(Edit::class, ['user' => $unused])->call('delete', 'Vytvořeno omylem')->assertRedirect(route('users.index'));
        $this->assertModelMissing($unused);
    }

    public function test_delegated_roles_are_managed_from_the_account_page(): void
    {
        $user = User::factory()->create();
        $point = ServicePoint::factory()->create();
        $foreignPoint = ServicePoint::factory()->create();
        $this->actingAs($this->admin);

        $component = Livewire::test(Edit::class, ['user' => $user])
            ->set('queueId', $point->virtual_queue_id)->set('servicePointId', $foreignPoint->id)
            ->call('assignRole')->assertDispatched('toast', variant: 'error')
            ->set('queueId', $point->virtual_queue_id)->set('servicePointId', $point->id)
            ->call('assignRole')->assertDispatched('toast', variant: 'success');

        $assignment = $user->roleAssignments()->sole();
        $this->assertSame(Role::ServicePointWorker, $assignment->role);

        $component->call('revokeRole', $assignment->id, 'Změna směny');
        $this->assertSame(0, $user->roleAssignments()->count());
    }

    public function test_a_deactivated_account_cannot_sign_in(): void
    {
        User::factory()->create(['email' => 'off@example.test', 'deactivated_at' => now()]);

        Livewire::test(Login::class)
            ->set('email', 'off@example.test')->set('password', 'password')->call('login')
            ->assertHasErrors('email')->assertSet('password', '');
        $this->post(route('login.store'), ['email' => 'off@example.test', 'password' => 'password']);

        $this->assertGuest();
    }

    public function test_deactivation_ends_a_running_session(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('dashboard'))->assertOk();

        app(UserAdministration::class)->deactivate($user, $this->admin);

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_password_reset_ends_other_sessions(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('dashboard'))->assertOk();

        app(UserAdministration::class)->resetPassword($user->fresh());
        $this->app['auth']->forgetGuards();
        $this->actingAs($user->fresh())->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_a_temporary_password_only_leads_to_the_password_form(): void
    {
        $user = User::factory()->create(['must_change_password' => true]);
        $this->actingAs($user);

        $this->get(route('dashboard'))->assertRedirect(route('account.password'));
        $this->get(route('account.password'))->assertOk();

        Livewire::test(ChangePassword::class)
            ->set('current_password', 'password')
            ->set('password', 'Nove-Heslo-123')
            ->set('password_confirmation', 'Nove-Heslo-123')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('password', '')
            ->assertRedirect(route('dashboard'));

        $this->assertFalse($user->refresh()->must_change_password);
        $this->assertTrue(Hash::check('Nove-Heslo-123', $user->password));
    }

    public function test_changing_ones_own_password_needs_the_current_one(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        Livewire::test(ChangePassword::class)
            ->set('current_password', 'wrong')
            ->set('password', 'Nove-Heslo-123')
            ->set('password_confirmation', 'Nove-Heslo-123')
            ->call('save')
            ->assertHasErrors('current_password')
            ->assertSet('current_password', '');

        $this->assertTrue(Hash::check('password', $user->refresh()->password));
    }

    public function test_user_management_never_reopens_first_setup(): void
    {
        config(['app.first_setup_email' => 'x@example.test', 'app.first_setup_token' => str_repeat('a', 64)]);
        $second = User::factory()->create(['is_super_admin' => true]);

        app(UserAdministration::class)->delete($second, $this->admin);

        $this->get(route('setup.show'))->assertNotFound();
    }

    public function test_the_recovery_command_sets_a_new_password_without_mail(): void
    {
        $user = User::factory()->create(['deactivated_at' => now()]);

        $this->artisan('noq:reset-password', ['email' => $user->email, '--activate' => true])->assertSuccessful();

        $this->assertTrue($user->refresh()->isActive());
        $this->assertTrue($user->must_change_password);
        $this->assertFalse(Hash::check('password', $user->password));
    }

    public function test_public_self_registration_stays_disabled(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', [])->assertNotFound();
    }
}
