<?php

namespace Tests\Feature\Auth;

use App\Livewire\Auth\FirstSetup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class FirstSetupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.first_setup_email' => 'owner@example.test',
            'app.first_setup_token' => str_repeat('x', 64),
        ]);
    }

    /** @return array<string, string> */
    private function payload(): array
    {
        return [
            'name' => 'System Owner',
            'email' => 'owner@example.test',
            'setupToken' => str_repeat('x', 64),
            'password' => 'Test-password-42!',
            'password_confirmation' => 'Test-password-42!',
        ];
    }

    public function test_setup_creates_super_admin_and_permanently_closes(): void
    {
        $this->get(route('setup.show'))->assertOk()->assertSeeLivewire(FirstSetup::class);

        $stale = Livewire::test(FirstSetup::class)->set($this->payload());

        Livewire::test(FirstSetup::class)
            ->set($this->payload())
            ->call('complete')
            ->assertHasNoErrors()
            ->assertRedirect(route('login'));

        $user = User::query()->sole();
        $this->assertTrue($user->is_super_admin);
        $this->assertSame('owner@example.test', $user->email);
        $this->assertTrue(Hash::check('Test-password-42!', $user->password));
        $this->assertNotNull(DB::table('installation_state')->where('id', 1)->value('completed_at'));
        // The installation is usable at once: one organization that this person administers.
        $this->assertSame(1, DB::table('organization_user')->where('user_id', $user->id)->where('role', 'admin')->count());
        $this->assertDatabaseCount('organizations', 1);

        $this->get(route('setup.show'))->assertNotFound();
        $stale->call('complete')->assertNotFound();

        $user->delete();
        $this->get(route('setup.show'))->assertNotFound();
        Livewire::test(FirstSetup::class)->assertNotFound();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_wrong_email_or_token_cannot_create_an_account(): void
    {
        Livewire::test(FirstSetup::class)
            ->set(array_replace($this->payload(), ['email' => 'attacker@example.test']))
            ->call('complete')->assertHasErrors('setupToken');

        Livewire::test(FirstSetup::class)
            ->set(array_replace($this->payload(), ['setupToken' => 'incorrect']))
            ->call('complete')->assertHasErrors('setupToken');

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseHas('installation_state', ['id' => 1, 'completed_at' => null]);
    }

    public function test_setup_is_disabled_without_configuration(): void
    {
        config(['app.first_setup_token' => '']);

        $this->get(route('setup.show'))->assertNotFound();
        Livewire::test(FirstSetup::class)->assertNotFound();
    }

    public function test_existing_super_admin_blocks_setup(): void
    {
        User::factory()->create(['is_super_admin' => true]);

        $this->get(route('setup.show'))->assertNotFound();
        Livewire::test(FirstSetup::class)->assertNotFound();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_validation_failure_does_not_consume_setup_or_return_secrets(): void
    {
        Livewire::test(FirstSetup::class)
            ->set(array_replace($this->payload(), ['password_confirmation' => 'different']))
            ->call('complete')
            ->assertHasErrors('password')
            ->assertSet('setupToken', '')
            ->assertSet('password', '')
            ->assertSet('password_confirmation', '');

        $this->assertDatabaseHas('installation_state', ['id' => 1, 'completed_at' => null]);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_existing_account_is_not_overwritten_or_promoted(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.test']);

        Livewire::test(FirstSetup::class)
            ->set($this->payload())
            ->call('complete')->assertHasErrors('email');

        $this->assertFalse($user->refresh()->is_super_admin);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_cli_grant_also_permanently_closes_setup(): void
    {
        $user = User::factory()->create();

        $this->artisan('noq:super-admin', ['email' => $user->email])->assertSuccessful();
        // The last super admin cannot be revoked, so a second one stands in while the first is.
        $other = User::factory()->create(['is_super_admin' => true]);
        $this->artisan('noq:super-admin', ['email' => $user->email, '--revoke' => true])->assertSuccessful();
        $other->delete();

        $this->get(route('setup.show'))->assertNotFound();
        Livewire::test(FirstSetup::class)->assertNotFound();
    }

    public function test_livewire_action_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            Livewire::test(FirstSetup::class)
                ->set(array_replace($this->payload(), ['setupToken' => 'incorrect']))
                ->call('complete')->assertHasErrors('setupToken');
        }

        Livewire::test(FirstSetup::class)
            ->set($this->payload())
            ->call('complete')->assertHasErrors('setupToken');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_authenticated_users_cannot_access_setup(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('setup.show'))->assertNotFound();
        Livewire::test(FirstSetup::class)->assertNotFound();
    }
}
