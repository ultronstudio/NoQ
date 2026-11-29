<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
            'setup_token' => str_repeat('x', 64),
            'password' => 'Test-password-42!',
            'password_confirmation' => 'Test-password-42!',
        ];
    }

    public function test_setup_creates_super_admin_and_permanently_closes(): void
    {
        $this->get(route('setup.show'))->assertOk();
        $this->post(route('setup.store'), $this->payload())->assertRedirect(route('login'));

        $user = User::query()->sole();
        $this->assertTrue($user->is_super_admin);
        $this->assertSame('owner@example.test', $user->email);
        $this->assertTrue(Hash::check('Test-password-42!', $user->password));
        $this->assertNotNull(DB::table('installation_state')->where('id', 1)->value('completed_at'));

        $this->get(route('setup.show'))->assertNotFound();
        $this->post(route('setup.store'), $this->payload())->assertNotFound();

        $user->delete();
        $this->get(route('setup.show'))->assertNotFound();
        $this->post(route('setup.store'), $this->payload())->assertNotFound();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_wrong_email_or_token_cannot_create_an_account(): void
    {
        $this->post(route('setup.store'), array_replace($this->payload(), [
            'email' => 'attacker@example.test',
        ]))->assertForbidden();

        $this->post(route('setup.store'), array_replace($this->payload(), [
            'setup_token' => 'incorrect',
        ]))->assertForbidden();

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseHas('installation_state', ['id' => 1, 'completed_at' => null]);
    }

    public function test_setup_is_disabled_without_configuration(): void
    {
        config(['app.first_setup_token' => '']);

        $this->get(route('setup.show'))->assertNotFound();
        $this->post(route('setup.store'), $this->payload())->assertNotFound();
    }

    public function test_existing_super_admin_blocks_setup(): void
    {
        User::factory()->create(['is_super_admin' => true]);

        $this->get(route('setup.show'))->assertNotFound();
        $this->post(route('setup.store'), $this->payload())->assertNotFound();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_validation_failure_does_not_consume_setup_or_flash_secrets(): void
    {
        $this->post(route('setup.store'), array_replace($this->payload(), [
            'password_confirmation' => 'different',
        ]))->assertSessionHasErrors('password')
            ->assertSessionMissing('_old_input.setup_token')
            ->assertSessionMissing('_old_input.password');

        $this->assertDatabaseHas('installation_state', ['id' => 1, 'completed_at' => null]);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_existing_account_is_not_overwritten_or_promoted(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.test']);

        $this->post(route('setup.store'), $this->payload())->assertSessionHasErrors('email');

        $this->assertFalse($user->refresh()->is_super_admin);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_cli_grant_also_permanently_closes_setup(): void
    {
        $user = User::factory()->create();

        $this->artisan('noq:super-admin', ['email' => $user->email])->assertSuccessful();
        $this->artisan('noq:super-admin', ['email' => $user->email, '--revoke' => true])->assertSuccessful();

        $this->get(route('setup.show'))->assertNotFound();
        $this->post(route('setup.store'), $this->payload())->assertNotFound();
    }
}
