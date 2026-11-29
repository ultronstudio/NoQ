<?php

namespace Tests\Feature\Auth;

use App\Livewire\Auth\Login;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class InstallationNoticeTest extends TestCase
{
    use RefreshDatabase;

    private const NOTICE = 'Nastavení aplikace zatím nebylo dokončeno.';

    public function test_unfinished_installation_shows_a_generic_notice_on_both_pages(): void
    {
        config([
            'app.first_setup_email' => 'private-owner@example.test',
            'app.first_setup_token' => str_repeat('secret', 10),
        ]);

        foreach (['home', 'login'] as $route) {
            $this->get(route($route))
                ->assertOk()
                ->assertSeeText(self::NOTICE)
                ->assertSeeText('Pro zahájení provozu musí správce aplikace dokončit její nastavení.')
                ->assertDontSee('private-owner@example.test')
                ->assertDontSee(str_repeat('secret', 10))
                ->assertDontSee('/first-setup');
        }
    }

    public function test_notice_is_visible_even_without_setup_credentials(): void
    {
        config([
            'app.first_setup_email' => '',
            'app.first_setup_token' => '',
        ]);

        $this->get(route('home'))->assertSeeText(self::NOTICE);
        $this->get(route('login'))->assertSeeText(self::NOTICE)->assertDontSeeLivewire(Login::class);
    }

    public function test_completed_installation_hides_the_notice_even_without_users(): void
    {
        DB::table('installation_state')->where('id', 1)->update(['completed_at' => now()]);

        $this->get(route('home'))->assertOk()->assertDontSeeText(self::NOTICE);
        $this->get(route('login'))->assertOk()->assertDontSeeText(self::NOTICE)->assertSeeLivewire(Login::class);
    }

    public function test_existing_super_admin_hides_the_notice(): void
    {
        User::factory()->create(['is_super_admin' => true]);

        $this->get(route('home'))->assertOk()->assertDontSeeText(self::NOTICE);
        $this->get(route('login'))->assertOk()->assertDontSeeText(self::NOTICE)->assertSeeLivewire(Login::class);
    }

    public function test_login_is_not_rendered_or_accepted_before_setup(): void
    {
        $user = User::factory()->create();

        $this->get(route('login'))->assertOk()->assertDontSeeLivewire(Login::class);
        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertStatus(503);

        Livewire::test(Login::class)->assertStatus(503);
        $this->assertGuest();
    }

    public function test_stale_livewire_login_is_rejected_if_installation_is_incomplete(): void
    {
        DB::table('installation_state')->where('id', 1)->update(['completed_at' => now()]);
        $user = User::factory()->create();

        $login = Livewire::test(Login::class)
            ->set('email', $user->email)
            ->set('password', 'password');

        DB::table('installation_state')->where('id', 1)->update(['completed_at' => null]);

        $login->call('login')->assertStatus(503);
        $this->assertGuest();
    }

    public function test_livewire_login_works_after_setup(): void
    {
        DB::table('installation_state')->where('id', 1)->update(['completed_at' => now()]);
        $user = User::factory()->create();

        Livewire::test(Login::class)
            ->set('email', $user->email)
            ->set('password', 'password')
            ->call('login')
            ->assertHasNoErrors()
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
    }
}
