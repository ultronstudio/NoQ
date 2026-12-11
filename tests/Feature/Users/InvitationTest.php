<?php

namespace Tests\Feature\Users;

use App\Actions\Users\AccountLinks;
use App\Actions\Users\UserAdministration;
use App\Enums\AccountLinkPurpose;
use App\Enums\AccountMailStatus;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Exceptions\UserAdministrationException;
use App\Http\Controllers\AccountLinkController;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\SetPassword;
use App\Livewire\Users\Edit;
use App\Livewire\Users\Index;
use App\Models\AuditLog;
use App\Models\RoleAssignment;
use App\Models\ServicePoint;
use App\Models\User;
use App\Notifications\AccountLinkNotification;
use App\Support\Demo\DemoAccounts;
use App\Support\Mail\MailDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    use RefreshDatabase;

    private const string PASSWORD = 'Nove-Heslo-123456';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_super_admin' => true]);
        DB::table('installation_state')->update(['completed_at' => now()]);
    }

    private function links(): AccountLinks
    {
        return app(AccountLinks::class);
    }

    /**
     * @return array{0: User, 1: string} A pending account and a working token.
     */
    private function invited(string $email = 'novy@example.test'): array
    {
        $user = app(UserAdministration::class)->invite('Nový Zaměstnanec', $email);
        $url = $this->links()->handOver($user, AccountLinkPurpose::Invitation);

        return [$user->refresh(), basename(parse_url($url, PHP_URL_PATH))];
    }

    private function form(User $user, string $token, string $password = self::PASSWORD): Testable
    {
        session([AccountLinkController::sessionKey(AccountLinkPurpose::Invitation, $user->id) => $token]);

        return Livewire::test(SetPassword::class, ['userId' => $user->id, 'purpose' => 'invitation'])
            ->set('password', $password)
            ->set('password_confirmation', $password)
            ->call('save');
    }

    private function canSignIn(string $email, string $password = self::PASSWORD): bool
    {
        Livewire::test(Login::class)->set('email', $email)->set('password', $password)->call('login');
        $signedIn = auth()->check();
        auth()->logout();

        return $signedIn;
    }

    public function test_following_the_emailed_link_activates_the_account(): void
    {
        Notification::fake();
        $this->actingAs($this->admin);
        Livewire::test(Index::class)->set('name', 'Eva')->set('email', 'eva@example.test')->call('create');
        auth()->logout();

        $user = User::query()->where('email', 'eva@example.test')->sole();
        $url = Notification::sent($user, AccountLinkNotification::class)->sole()->url;
        $this->assertStringStartsWith(config('app.url').'/invitation/'.$user->id.'/', $url);

        // The token leaves the address bar immediately and opening the link uses nothing up.
        $this->get($url)->assertRedirect(route('invitation.show', ['userId' => $user->id]));
        $this->get(route('invitation.show', ['userId' => $user->id]))
            ->assertOk()->assertSee('eva@example.test')
            ->assertHeader('Cache-Control', 'max-age=0, must-revalidate, no-cache, no-store, private');

        Livewire::test(SetPassword::class, ['userId' => $user->id, 'purpose' => 'invitation'])
            ->set('password', self::PASSWORD)->set('password_confirmation', self::PASSWORD)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('login'));

        $user->refresh();
        $this->assertFalse($user->activation_pending);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertSame(0, DB::table('invitation_tokens')->count());
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::AccountActivated)->exists());
        $this->assertTrue($this->canSignIn('eva@example.test'));
    }

    public function test_a_handed_over_link_does_not_verify_the_mailbox(): void
    {
        [$user, $token] = $this->invited();

        $this->form($user, $token)->assertRedirect(route('login'));

        $this->assertNull($user->refresh()->email_verified_at);
    }

    public function test_a_pending_account_cannot_sign_in_by_any_route(): void
    {
        [$user] = $this->invited();
        // Even if somebody knew the stored password.
        $user->forceFill(['password' => self::PASSWORD])->save();

        $this->assertFalse($this->canSignIn($user->email));
        $this->post(route('login.store'), ['email' => $user->email, 'password' => self::PASSWORD]);
        $this->assertGuest();
        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_only_hashes_of_tokens_are_stored(): void
    {
        [$user, $token] = $this->invited();

        $stored = DB::table('invitation_tokens')->where('email', $user->email)->value('token');
        $this->assertNotSame($token, $stored);
        $this->assertTrue(Hash::check($token, $stored));
    }

    public function test_a_token_works_once(): void
    {
        [$user, $token] = $this->invited();
        $this->form($user, $token);

        $this->assertNull($this->links()->use($user->id, AccountLinkPurpose::Invitation, $token, 'Jine-Heslo-654321'));
        $this->assertTrue(Hash::check(self::PASSWORD, $user->refresh()->password));
    }

    public function test_a_token_expires_after_the_configured_time(): void
    {
        $this->assertSame(1440, AccountLinkPurpose::Invitation->lifetimeInMinutes());
        [$user, $token] = $this->invited();

        $this->travel(1439)->minutes();
        $this->assertNotNull($this->links()->isValid($user->id, AccountLinkPurpose::Invitation, $token));

        $this->travel(2)->minutes();
        $this->form($user, $token)->assertSee('neplatný, vypršel');
        $this->assertTrue($user->refresh()->activation_pending);
    }

    public function test_resending_replaces_the_previous_invitation(): void
    {
        Notification::fake();
        [$user, $first] = $this->invited();
        $this->actingAs($this->admin);

        Livewire::test(Edit::class, ['user' => $user])->call('resendInvitation')->assertDispatched('toast', variant: 'success');

        $url = Notification::sent($user, AccountLinkNotification::class)->sole()->url;
        $this->assertNull($this->links()->isValid($user->id, AccountLinkPurpose::Invitation, $first));
        $this->assertNotNull($this->links()->isValid($user->id, AccountLinkPurpose::Invitation, basename($url)));
    }

    public function test_resending_is_throttled(): void
    {
        Notification::fake();
        [$user] = $this->invited();
        $this->actingAs($this->admin);

        $component = Livewire::test(Edit::class, ['user' => $user]);

        for ($i = 0; $i < 4; $i++) {
            $component->call('resendInvitation');
        }

        Notification::assertSentToTimes($user, AccountLinkNotification::class, 3);
    }

    public function test_a_revoked_invitation_cannot_be_used_and_forgot_password_does_not_replace_it(): void
    {
        Notification::fake();
        [$user, $token] = $this->invited();
        $this->actingAs($this->admin);

        Livewire::test(Edit::class, ['user' => $user])->call('revokeInvitation', 'Přiděleno omylem');
        auth()->logout();
        $this->links()->requestReset($user->email);

        $this->form($user, $token)->assertSee('neplatný, vypršel');
        $this->assertTrue($user->refresh()->activation_pending);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        Notification::assertNothingSent();
    }

    public function test_showing_the_link_needs_the_administrators_password_and_stays_out_of_the_snapshot(): void
    {
        [$user] = $this->invited();
        $this->actingAs($this->admin);

        Livewire::test(Edit::class, ['user' => $user])->call('handOverInvitation')->assertHasErrors('currentPassword');

        $component = Livewire::test(Edit::class, ['user' => $user])
            ->set('currentPassword', 'password')->call('handOverInvitation')->assertHasNoErrors();
        $url = $component->viewData('handOverUrl');

        $this->assertNotEmpty($url);
        $this->assertStringNotContainsString(basename($url), json_encode($component->snapshot));
        $component->call('$refresh')->assertDontSee(basename($url));
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::InvitationLinkHandedOver)->exists());
        $this->assertStringNotContainsString(basename($url), AuditLog::query()->get()->toJson());
    }

    public function test_neither_the_token_nor_the_password_appear_in_the_form_snapshot(): void
    {
        [$user, $token] = $this->invited();
        session([AccountLinkController::sessionKey(AccountLinkPurpose::Invitation, $user->id) => $token]);

        $component = Livewire::test(SetPassword::class, ['userId' => $user->id, 'purpose' => 'invitation'])
            ->set('password', 'kratke')->set('password_confirmation', 'jine')->call('save')
            ->assertHasErrors('password')
            ->assertSet('password', '')->assertSet('password_confirmation', '');

        $this->assertStringNotContainsString($token, json_encode($component->snapshot));
        $this->assertStringNotContainsString('kratke', json_encode($component->snapshot));
        $this->assertTrue($user->refresh()->activation_pending);
    }

    public function test_the_form_cannot_be_pointed_at_another_account(): void
    {
        [$user, $token] = $this->invited();
        [$other] = $this->invited('jiny@example.test');

        // A token of one account does not open another one.
        $this->assertNull($this->links()->use($other->id, AccountLinkPurpose::Invitation, $token, self::PASSWORD));
        // An invitation token is not a reset token.
        $this->assertNull($this->links()->use($user->id, AccountLinkPurpose::PasswordReset, $token, self::PASSWORD));

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(SetPassword::class, ['userId' => $user->id, 'purpose' => 'invitation'])->set('userId', $other->id);
    }

    public function test_changing_the_email_invalidates_the_invitation(): void
    {
        [$user, $token] = $this->invited();
        $this->actingAs($this->admin);

        Livewire::test(Edit::class, ['user' => $user])
            ->set('email', 'opraveny@example.test')->call('saveProfile')->assertHasErrors('currentPassword');
        $this->assertSame('novy@example.test', $user->refresh()->email);

        Livewire::test(Edit::class, ['user' => $user])
            ->set('email', 'opraveny@example.test')->set('currentPassword', 'password')->call('saveProfile')->assertHasNoErrors();

        $this->assertNull($this->links()->isValid($user->id, AccountLinkPurpose::Invitation, $token));
        $this->assertSame(0, DB::table('invitation_tokens')->count());
    }

    public function test_deactivation_invalidates_the_invitation_and_nothing_new_can_be_issued(): void
    {
        [$user, $token] = $this->invited();
        $users = app(UserAdministration::class);

        $users->deactivate($user, $this->admin);
        $users->activate($user);

        $this->assertNull($this->links()->isValid($user->id, AccountLinkPurpose::Invitation, $token));

        $users->deactivate($user, $this->admin);
        $this->expectException(UserAdministrationException::class);
        $this->links()->handOver($user, AccountLinkPurpose::Invitation);
    }

    public function test_an_undeliverable_invitation_is_reported_and_can_be_repeated(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        Log::spy();
        $this->actingAs($this->admin);

        $component = Livewire::test(Index::class)->set('name', 'Petr')->set('email', 'petr@example.test')->call('create');
        $user = User::query()->where('email', 'petr@example.test')->sole();

        $this->assertSame(AccountMailStatus::Failed, $user->account_mail_status);
        $url = $component->viewData('created')['url'];
        $this->assertNotEmpty($url);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => ! str_contains($message.json_encode($context), basename($url)),
        );

        Livewire::test(Edit::class, ['user' => $user])
            ->assertSee('nepodařilo odeslat')
            ->call('resendInvitation')
            ->assertDispatched('toast', variant: 'error')
            // Resending never reveals a link without the password confirmation.
            ->assertViewHas('handOverUrl', null);
    }

    public function test_public_instances_never_send_links_through_a_logging_transport(): void
    {
        config(['noq.instance' => 'production']);

        foreach (['log', 'array', 'failover', 'neexistuje'] as $mailer) {
            config(['mail.default' => $mailer]);
            $this->assertFalse(MailDelivery::available(), $mailer);
        }

        config(['mail.default' => 'smtp']);
        $this->assertTrue(MailDelivery::available());

        config(['mail.default' => 'log']);
        Notification::fake();
        $user = app(UserAdministration::class)->invite('X', 'x@example.test');
        $delivery = $this->links()->send($user, AccountLinkPurpose::Invitation, handOverIfUndelivered: true);

        $this->assertSame(AccountMailStatus::Unavailable, $delivery->status);
        $this->assertNotNull($delivery->url);
        Notification::assertNothingSent();
    }

    public function test_the_demo_sends_nothing_and_its_accounts_cannot_be_taken_over(): void
    {
        $account = User::factory()->create(['email' => DemoAccounts::ALL['owner']['email']]);
        config(['noq.instance' => 'demo', 'mail.default' => 'smtp']);
        Notification::fake();

        $this->assertFalse(MailDelivery::available());
        $this->links()->requestReset($account->email);

        foreach (AccountLinkPurpose::cases() as $purpose) {
            try {
                $this->links()->handOver($account, $purpose);
                $this->fail('A public demo account got a link.');
            } catch (UserAdministrationException) {
            }
        }

        Notification::assertNothingSent();
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_a_pending_account_is_not_a_present_worker_and_cannot_become_super_admin(): void
    {
        [$user] = $this->invited();
        $point = ServicePoint::factory()->create();
        RoleAssignment::factory()->create([
            'user_id' => $user->id, 'role' => Role::ServicePointWorker,
            'virtual_queue_id' => $point->virtual_queue_id, 'service_point_id' => $point->id,
        ]);

        $this->assertFalse(ServicePoint::query()->available()->whereKey($point->id)->exists());
        $this->expectException(UserAdministrationException::class);
        app(UserAdministration::class)->setSuperAdmin($user, true, $this->admin);
    }

    public function test_the_command_line_invites_and_prints_the_link(): void
    {
        $this->artisan('noq:create-user', ['email' => 'cli@example.test', 'name' => 'CLI', '--link' => true])
            ->expectsOutputToContain('/invitation/')
            ->assertSuccessful();

        $this->assertTrue(User::query()->where('email', 'cli@example.test')->sole()->activation_pending);
    }
}
