<?php

namespace Tests\Feature\Instance;

use App\Actions\Organizations\ChangeOrganizationStatus;
use App\Actions\Organizations\OrganizationAdministration;
use App\Actions\Queue\JoinQueue;
use App\Actions\Users\UserAdministration;
use App\Enums\Instance;
use App\Enums\OrganizationStatus;
use App\Exceptions\Queue\QueueDomainException;
use App\Exceptions\UserAdministrationException;
use App\Livewire\Account\ChangePassword;
use App\Livewire\Organization\Settings;
use App\Livewire\Users\Edit;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\QueueEntry;
use App\Models\QueueSession;
use App\Models\User;
use App\Models\VirtualQueue;
use App\Providers\AppServiceProvider;
use App\Support\Demo\DemoAccounts;
use App\Support\Demo\DemoReset;
use App\Support\Demo\SampleData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class InstanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['noq.demo.password' => 'demo-'.bin2hex(random_bytes(8))]);
    }

    private function useInstance(?string $name, bool $resetEnabled = true): void
    {
        config(['noq.instance' => $name, 'noq.demo.reset_enabled' => $resetEnabled]);
    }

    private function demo(): void
    {
        $this->useInstance('demo');
        $this->artisan('noq:demo-reset', ['--initialize' => true])->assertSuccessful();
    }

    private function account(string $role): User
    {
        return User::query()->where('email', DemoAccounts::ALL[$role]['email'])->sole();
    }

    public function test_missing_or_unknown_configuration_unlocks_nothing(): void
    {
        foreach ([null, '', 'Demo', 'prod'] as $value) {
            $this->useInstance($value);

            $this->assertSame(Instance::Production, Instance::current());
            $this->assertFalse(Instance::allowsIndexing());
            $this->assertFalse(Instance::allowsSampleData());
            $this->artisan('noq:demo-reset')->assertFailed();
            $this->artisan('noq:demo-reset', ['--initialize' => true])->assertFailed();
            $this->artisan('noq:sample-data')->assertFailed();
            $this->post(route('demo.login', 'admin'))->assertNotFound();
        }

        $this->assertSame(0, User::query()->count());
    }

    public function test_only_explicit_production_may_be_indexed(): void
    {
        config(['metadata.indexable' => true]);

        foreach (['local' => false, 'staging' => false, 'demo' => false, 'production' => true] as $name => $indexable) {
            $this->useInstance($name);

            $robots = $this->get('/robots.txt')->getContent();
            $this->assertSame($indexable, str_contains($robots, 'Allow: /'), $name);
        }
    }

    public function test_public_deployments_never_run_with_debug_output(): void
    {
        $this->useInstance('staging');
        config(['app.debug' => true]);

        (new AppServiceProvider($this->app))->boot();

        $this->assertFalse(config('app.debug'));
    }

    public function test_the_demo_never_sends_mail(): void
    {
        $this->useInstance('demo');
        config(['mail.default' => 'smtp']);

        (new AppServiceProvider($this->app))->boot();

        $this->assertSame('array', config('mail.default'));
    }

    public function test_reset_refuses_staging_and_production_even_if_enabled(): void
    {
        $this->demo();

        foreach (['staging', 'production', 'local'] as $name) {
            $this->useInstance($name);
            $this->artisan('noq:demo-reset')->assertFailed();
        }
    }

    public function test_reset_needs_a_configured_demo_password(): void
    {
        $this->useInstance('demo');
        config(['noq.demo.password' => null]);

        $this->artisan('noq:demo-reset', ['--initialize' => true])->assertFailed();

        $this->assertSame(0, User::query()->count());
    }

    public function test_reset_needs_to_be_enabled_explicitly(): void
    {
        $this->demo();
        $this->useInstance('demo', resetEnabled: false);

        $this->artisan('noq:demo-reset')->assertFailed();
    }

    public function test_reset_refuses_a_database_that_was_not_claimed_for_the_demo(): void
    {
        // A demo configuration pointed at a database with real data by mistake.
        $real = User::factory()->create();
        $this->useInstance('demo');

        $this->artisan('noq:demo-reset')->assertFailed();
        $this->artisan('noq:demo-reset', ['--initialize' => true])->assertFailed();

        $this->assertModelExists($real);
    }

    public function test_reset_does_not_run_concurrently(): void
    {
        $this->demo();
        $lock = Cache::lock('noq:demo-reset', 60);
        $lock->get();

        $this->artisan('noq:demo-reset')->assertFailed();
        $lock->release();
        $this->artisan('noq:demo-reset')->assertSuccessful();
    }

    public function test_reset_restores_the_initial_state_with_working_accounts_and_stable_links(): void
    {
        $this->demo();
        User::factory()->create(['email' => 'visitor-made@example.test']);
        VirtualQueue::factory()->create(['name' => 'Vandalism']);

        $this->artisan('noq:demo-reset')->assertSuccessful();

        $this->assertSame(count(DemoAccounts::ALL), User::query()->count());
        $this->assertSame(3, VirtualQueue::query()->count());
        $this->get(route('queue.public', SampleData::OFFICE_PUBLIC_ID))->assertOk();

        foreach (DemoAccounts::ALL as $key => $account) {
            $user = $this->account($key);
            $this->assertTrue(Hash::check(config('noq.demo.password'), $user->password));
            $this->assertTrue($user->isActive());
        }

        foreach (['waiting', 'called', 'completed', 'cancelled', 'no_show'] as $status) {
            $this->assertTrue(QueueEntry::query()->where('status', $status)->exists(), $status);
        }
    }

    public function test_the_scheduled_reset_waits_for_the_configured_interval(): void
    {
        $this->demo();
        $marker = VirtualQueue::factory()->create();

        $this->artisan('noq:demo-reset', ['--if-due' => true])->assertSuccessful();
        $this->assertModelExists($marker);

        Carbon::setTestNow(now()->addHours(25));
        $this->assertTrue(app(DemoReset::class)->isDue());
        $this->artisan('noq:demo-reset', ['--if-due' => true])->assertSuccessful();
        $this->assertModelMissing($marker);
        Carbon::setTestNow();
    }

    public function test_demo_accounts_cannot_be_changed_by_anyone_in_the_demo(): void
    {
        $this->demo();
        $admin = $this->account('admin');
        $owner = $this->account('owner');
        $users = app(UserAdministration::class);

        foreach ([
            fn () => $users->update($owner, 'X', 'x@example.test'),
            fn () => $users->resetPassword($owner),
            fn () => $users->changeOwnPassword($owner, 'Something-Else-1'),
            fn () => $users->deactivate($owner, $admin),
            fn () => $users->delete($owner, $admin),
            fn () => $users->setSuperAdmin($admin, false, null),
        ] as $operation) {
            try {
                $operation();
                $this->fail('A public demo account was changed.');
            } catch (UserAdministrationException) {
            }
        }

        $this->actingAs($owner);
        Livewire::test(ChangePassword::class)
            ->set('current_password', config('noq.demo.password'))
            ->set('password', 'Something-Else-1')
            ->set('password_confirmation', 'Something-Else-1')
            ->call('save')
            ->assertHasErrors('password');

        $this->assertTrue(Hash::check(config('noq.demo.password'), $owner->refresh()->password));
    }

    public function test_the_demo_admin_can_manage_visitor_accounts_but_not_create_admins(): void
    {
        $this->demo();
        $admin = $this->account('admin');
        $user = app(UserAdministration::class)->invite('Návštěvník', 'n@example.test');
        $this->actingAs($admin);

        Livewire::test(Edit::class, ['user' => $user])
            ->set('currentPassword', config('noq.demo.password'))
            ->call('grantSuperAdmin')
            ->assertDispatched('toast', variant: 'error')
            ->call('deactivate', 'Duplicitní účet')
            ->assertDispatched('toast', variant: 'success');

        $this->assertFalse($user->refresh()->is_super_admin);
    }

    public function test_demo_limits_bound_resource_use(): void
    {
        $this->demo();
        config(['noq.demo.limits.tickets_per_session' => 1, 'noq.demo.limits.users' => 4]);
        $session = QueueSession::factory()->create();
        (new JoinQueue)($session);

        try {
            (new JoinQueue)($session);
            $this->fail('Ticket limit ignored.');
        } catch (QueueDomainException) {
        }

        $this->expectException(UserAdministrationException::class);
        app(UserAdministration::class)->invite('X', 'x@example.test');
    }

    public function test_one_click_login_works_only_for_the_fixed_roles(): void
    {
        $this->demo();

        $this->get(route('login'))->assertOk()->assertSee('Vyzkoušejte NoQ')->assertSee('veřejná demonstrační instance');
        $this->post(route('demo.login', 'root'))->assertNotFound();
        $this->post(route('demo.login', 'worker'))->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($this->account('worker'));
    }

    public function test_the_demo_has_one_protected_organization_and_reset_restores_it(): void
    {
        $this->demo();
        $demo = Organization::query()->sole();
        $admin = $this->account('admin');
        $this->actingAs($admin);

        foreach ([OrganizationStatus::Suspended, OrganizationStatus::Archived] as $status) {
            try {
                app(ChangeOrganizationStatus::class)($demo, $status, $admin, 'x');
                $this->fail('The demo organization was stopped.');
            } catch (UserAdministrationException) {
            }
        }

        Livewire::test(Settings::class)->set('name', 'Zničeno')->call('save')->assertDispatched('toast', variant: 'error');
        $this->assertSame('Demo organizace', $demo->refresh()->name);

        $administration = app(OrganizationAdministration::class);

        for ($i = 1; $i < config('noq.demo.limits.organizations'); $i++) {
            $administration->create(['name' => "Návštěvníkova {$i}"], $admin);
        }

        try {
            $administration->create(['name' => 'Moc'], $admin);
            $this->fail('Organization limit ignored.');
        } catch (UserAdministrationException) {
        }

        $this->artisan('noq:demo-reset')->assertSuccessful();

        $this->assertSame([DemoAccounts::ORGANIZATION_SLUG], Organization::query()->pluck('slug')->all());
        $this->assertSame(count(DemoAccounts::ALL), Membership::query()->count());
    }

    public function test_a_database_holding_an_organization_cannot_be_claimed_for_the_demo(): void
    {
        $organization = Organization::factory()->create();
        $this->useInstance('demo');

        $this->artisan('noq:demo-reset', ['--initialize' => true])->assertFailed();
        $this->artisan('noq:demo-reset')->assertFailed();

        $this->assertModelExists($organization);
    }

    public function test_production_shows_no_demo_features(): void
    {
        $this->useInstance('production');
        DB::table('installation_state')->update(['completed_at' => now()]);

        $this->get(route('login'))->assertOk()
            ->assertDontSee('Vyzkoušejte NoQ')
            ->assertDontSee('instance-banner')
            ->assertDontSee(config('noq.demo.password'));
        $this->artisan('db:seed', ['--force' => true]);

        $this->assertSame(0, User::query()->count());
    }

    public function test_staging_is_labelled_and_gets_sample_data_only_once(): void
    {
        $this->useInstance('staging');
        DB::table('installation_state')->update(['completed_at' => now()]);

        $this->artisan('noq:sample-data')->assertSuccessful();
        $this->artisan('noq:sample-data')->assertSuccessful();

        $this->assertSame(3, VirtualQueue::query()->count());
        $this->assertSame(3, User::query()->where('must_change_password', true)->count());
        $this->get('/')->assertSee('STAGING')->assertSee('Verze');
        $this->getJson('/version.json')->assertOk()->assertJsonPath('instance', 'staging');
    }

    public function test_security_headers_are_sent(): void
    {
        $this->get('/')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'same-origin');
    }
}
