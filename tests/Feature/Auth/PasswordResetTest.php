<?php

namespace Tests\Feature\Auth;

use App\Actions\Users\AccountLinks;
use App\Actions\Users\UserAdministration;
use App\Enums\AccountLinkPurpose;
use App\Enums\AuditAction;
use App\Exceptions\UserAdministrationException;
use App\Http\Controllers\AccountLinkController;
use App\Livewire\Auth\ForgotPassword;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\SetPassword;
use App\Livewire\Users\Edit;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\AccountLinkNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const string PASSWORD = 'Nove-Heslo-123456';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_super_admin' => true]);
        DB::table('installation_state')->update(['completed_at' => now()]);
        // The mail is sent after the response; run it at once here.
        $this->withoutDefer();
    }

    private function requestLink(string $email): void
    {
        Livewire::test(ForgotPassword::class)->set('email', $email)->call('send')->assertHasNoErrors()->assertSet('sent', true);
    }

    private function sentToken(User $user): string
    {
        return basename(Notification::sent($user, AccountLinkNotification::class)->last()->url);
    }

    public function test_the_login_page_offers_the_reset(): void
    {
        $this->get(route('login'))->assertSee('Zapomněli jste heslo?')->assertSee(route('password.request'));
        $this->get(route('password.request'))->assertOk();
    }

    public function test_a_forgotten_password_can_be_replaced(): void
    {
        Notification::fake();
        config(['session.driver' => 'database']);
        $user = User::factory()->create(['email' => 'jana@example.test', 'must_change_password' => true]);
        $remember = $user->remember_token;
        DB::table('sessions')->insert(['id' => 'x', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

        $this->requestLink('JANA@example.test');
        $token = $this->sentToken($user);

        $this->assertNotNull(app(AccountLinks::class)->use($user->id, AccountLinkPurpose::PasswordReset, $token, self::PASSWORD));

        $user->refresh();
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertFalse($user->must_change_password);
        $this->assertNotSame($remember, $user->remember_token);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::PasswordResetCompleted)->exists());
        $this->assertNull(app(AccountLinks::class)->use($user->id, AccountLinkPurpose::PasswordReset, $token, 'Dalsi-Heslo-98765'));
    }

    public function test_the_link_leads_to_a_working_form(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $this->requestLink($user->email);

        $this->get(route('password.reset', ['userId' => $user->id, 'token' => $this->sentToken($user)]))
            ->assertRedirect(route('password.set', ['userId' => $user->id]))
            ->assertSessionHas(AccountLinkController::sessionKey(AccountLinkPurpose::PasswordReset, $user->id));

        Livewire::test(SetPassword::class, ['userId' => $user->id, 'purpose' => 'reset'])
            ->set('password', self::PASSWORD)->set('password_confirmation', self::PASSWORD)
            ->call('save')->assertRedirect(route('login'));

        $this->assertTrue(Hash::check(self::PASSWORD, $user->refresh()->password));
    }

    public function test_the_answer_does_not_depend_on_whether_the_account_exists(): void
    {
        Notification::fake();
        $inactive = User::factory()->create(['deactivated_at' => now()]);
        $user = User::factory()->create();

        $answers = [];

        foreach ([$user->email, 'nikdo@example.test', $inactive->email] as $email) {
            $component = Livewire::test(ForgotPassword::class)->set('email', $email)->call('send')->assertHasNoErrors();
            $answers[] = trim(str_replace($email, '', strip_tags($component->html())));
        }

        $this->assertCount(1, array_unique($answers));
        Notification::assertSentToTimes($user, AccountLinkNotification::class, 1);
        Notification::assertNotSentTo($inactive, AccountLinkNotification::class);
    }

    public function test_requests_are_rate_limited(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        for ($i = 0; $i < 5; $i++) {
            $this->requestLink($user->email);
            $this->travel(2)->seconds();
        }

        // The broker allows one token a minute.
        Notification::assertSentToTimes($user, AccountLinkNotification::class, 1);

        Livewire::test(ForgotPassword::class)->set('email', $user->email)->call('send')->assertHasErrors('email');
    }

    public function test_a_newer_link_replaces_the_older_one_and_links_expire_after_an_hour(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $links = app(AccountLinks::class);

        $this->requestLink($user->email);
        $first = $this->sentToken($user);
        $this->travel(61)->seconds();
        $this->requestLink($user->email);
        $second = $this->sentToken($user);

        $this->assertNull($links->isValid($user->id, AccountLinkPurpose::PasswordReset, $first));
        $this->assertNotNull($links->isValid($user->id, AccountLinkPurpose::PasswordReset, $second));

        $this->travel(61)->minutes();
        $this->assertNull($links->use($user->id, AccountLinkPurpose::PasswordReset, $second, self::PASSWORD));
    }

    public function test_a_reset_never_reactivates_a_deactivated_account(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $this->requestLink($user->email);
        $token = $this->sentToken($user);

        app(UserAdministration::class)->deactivate($user, $this->admin);

        $this->assertNull(app(AccountLinks::class)->use($user->id, AccountLinkPurpose::PasswordReset, $token, self::PASSWORD));
        $this->assertFalse($user->refresh()->isActive());
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_a_forced_reset_stops_the_old_password_and_ends_sessions_at_once(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('dashboard'))->assertOk();
        $oldHash = $user->password;
        $this->actingAs($this->admin);

        Livewire::test(Edit::class, ['user' => $user])->call('resetPassword')->assertHasErrors('currentPassword');
        $this->assertSame($oldHash, $user->refresh()->password);

        Livewire::test(Edit::class, ['user' => $user])
            ->set('currentPassword', 'password')->call('resetPassword')->assertHasNoErrors()
            ->assertViewHas('handOverUrl', null);

        $user->refresh();
        $this->assertTrue($user->password_reset_required);
        $this->assertFalse(Hash::check('password', $user->password));
        $this->assertTrue(Notification::sent($user, AccountLinkNotification::class)->sole()->forced);

        auth()->logout();
        Livewire::test(Login::class)->set('email', $user->email)->set('password', 'password')->call('login')->assertHasErrors('email');
        $this->app['auth']->forgetGuards();
        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('login'));

        // The owner of the mailbox gets back in.
        $this->assertNotNull(app(AccountLinks::class)->use($user->id, AccountLinkPurpose::PasswordReset, $this->sentToken($user), self::PASSWORD));
        $this->assertFalse($user->refresh()->password_reset_required);
    }

    public function test_a_forced_reset_without_mail_shows_the_link_once(): void
    {
        config(['noq.instance' => 'production', 'mail.default' => 'log']);
        $user = User::factory()->create();
        $this->actingAs($this->admin);

        $component = Livewire::test(Edit::class, ['user' => $user])->set('currentPassword', 'password')->call('resetPassword');

        $this->assertStringContainsString('/reset-password/'.$user->id.'/', $component->viewData('handOverUrl'));
    }

    public function test_the_only_working_super_admin_cannot_lose_the_password(): void
    {
        User::factory()->create(['is_super_admin' => true, 'activation_pending' => true]);

        try {
            app(UserAdministration::class)->forcePasswordReset($this->admin);
            $this->fail('The only working super admin was locked out.');
        } catch (UserAdministrationException) {
        }

        $this->assertTrue(Hash::check('password', $this->admin->refresh()->password));
    }

    public function test_the_command_line_can_recover_the_only_super_admin_with_a_link(): void
    {
        $this->artisan('noq:reset-password', ['email' => $this->admin->email, '--link' => true])
            ->expectsOutputToContain('/reset-password/'.$this->admin->id.'/')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('password', $this->admin->refresh()->password));
    }

    public function test_the_email_has_html_and_text_parts_with_the_trusted_address(): void
    {
        config(['app.url' => 'https://noq.example']);
        $user = User::factory()->create();

        // A forged host must not influence where the link points.
        $this->get('http://zly.example/forgot-password');
        app(AccountLinks::class)->send($user, AccountLinkPurpose::PasswordReset);

        $message = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();

        foreach ([$message->getHtmlBody(), $message->getTextBody()] as $body) {
            $this->assertStringContainsString('https://noq.example/reset-password/'.$user->id.'/', $body);
            $this->assertStringNotContainsString('zly.example', $body);
            $this->assertStringContainsString('Odkaz platí 1 hodinu', $body);
        }

        $this->assertStringContainsString('alt="NoQ"', $message->getHtmlBody());
    }
}
