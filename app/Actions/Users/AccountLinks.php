<?php

namespace App\Actions\Users;

use App\Enums\AccountLinkPurpose;
use App\Enums\AccountMailStatus;
use App\Enums\AuditAction;
use App\Exceptions\UserAdministrationException;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\AccountLinkNotification;
use App\Support\DemoGuard;
use App\Support\Mail\MailDelivery;
use App\Support\Sessions;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Auth\Passwords\TokenRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

/**
 * Every one-time link: invitations and password resets. Tokens come from
 * Laravel's password brokers, which store only their hashes and expire them.
 *
 * Issuing, revoking and using a token all lock the account row first, so a
 * token can be used once even when two requests arrive at the same instant.
 */
final class AccountLinks
{
    public function __construct(private readonly DemoGuard $demo) {}

    /**
     * Issues a new link (older ones stop working) and e-mails it.
     *
     * @param  bool|Closure(User): bool  $handOverIfUndelivered  Return the URL when the e-mail could
     *                                                           not be sent; a closure decides under a lock.
     */
    public function send(
        User $user,
        AccountLinkPurpose $purpose,
        bool|Closure $handOverIfUndelivered = false,
        bool $forced = false,
        ?string $organizationName = null,
    ): AccountLinkDelivery {
        $token = $this->issue($user, $purpose);
        $status = $this->mail($user, $purpose, $token, $forced, $organizationName);

        if ($status === AccountMailStatus::Sent || $handOverIfUndelivered === false) {
            return new AccountLinkDelivery($status);
        }

        $mayHandOver = DB::transaction(function () use ($user, $handOverIfUndelivered): bool {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($handOverIfUndelivered !== true && ! $handOverIfUndelivered($locked)) {
                return false;
            }

            $this->markHandedOver($user);

            return true;
        });

        return new AccountLinkDelivery($status, $mayHandOver ? $this->url($user, $purpose, $token) : null);
    }

    /**
     * Issues a new link for somebody to pass on in person.
     */
    public function handOver(User $user, AccountLinkPurpose $purpose): string
    {
        $token = $this->issue($user, $purpose);
        $this->markHandedOver($user);

        return $this->url($user, $purpose, $token);
    }

    /**
     * "Forgot password". Silently does nothing for unknown or ineligible
     * addresses: the caller must not learn which accounts exist.
     */
    public function requestReset(string $email): void
    {
        // Creating a token nobody can receive would only destroy a link handed over before.
        if (! MailDelivery::available()) {
            return;
        }

        $user = User::query()->where('email', Str::lower(trim($email)))->first();

        if ($user === null
            || ! $this->eligible($user, AccountLinkPurpose::PasswordReset)
            || $this->tokens(AccountLinkPurpose::PasswordReset)->recentlyCreatedToken($user)) {
            return;
        }

        $this->send($user, AccountLinkPurpose::PasswordReset);
    }

    /**
     * Whether the link could still be used. Only for showing the form; use()
     * checks again under a lock.
     */
    public function isValid(int $userId, AccountLinkPurpose $purpose, #[SensitiveParameter] string $token): ?User
    {
        $user = User::query()->find($userId);

        return $user !== null && $this->eligible($user, $purpose) && $this->tokens($purpose)->exists($user, $token)
            ? $user
            : null;
    }

    /**
     * Sets the password chosen by the holder of the link and burns the link.
     *
     * @return User|null Null when the link is invalid, expired or already used.
     */
    public function use(int $userId, AccountLinkPurpose $purpose, #[SensitiveParameter] string $token, #[SensitiveParameter] string $password): ?User
    {
        return DB::transaction(function () use ($userId, $purpose, $token, $password): ?User {
            $user = User::query()->lockForUpdate()->find($userId);

            if ($user === null || ! $this->eligible($user, $purpose) || ! $this->tokens($purpose)->exists($user, $token)) {
                return null;
            }

            $user->forceFill([
                'password' => $password,
                'activation_pending' => false,
                'password_reset_required' => false,
                'must_change_password' => false,
                'remember_token' => Str::random(60),
                // Only a link that travelled by e-mail alone proves who owns the mailbox.
                'email_verified_at' => $user->account_link_handed_over ? null : now(),
                'account_link_handed_over' => false,
                'account_mail_status' => null,
                'account_mail_at' => null,
            ])->save();

            $this->revoke($user);
            Sessions::end($user);

            AuditLog::recordForAccount(
                $user,
                $purpose === AccountLinkPurpose::Invitation ? AuditAction::AccountActivated : AuditAction::PasswordResetCompleted,
                $user,
                'Provedl sám uživatel přes jednorázový odkaz.',
            );

            return $user;
        }, 3);
    }

    /**
     * Invalidates every outstanding link of the account.
     */
    public function revoke(User $user): void
    {
        foreach (AccountLinkPurpose::cases() as $purpose) {
            $this->tokens($purpose)->delete($user);
        }
    }

    /**
     * Until when the outstanding invitation works, or null when there is none.
     */
    public function expiresAt(User $user, AccountLinkPurpose $purpose): ?CarbonImmutable
    {
        $table = config()->string("auth.passwords.{$purpose->broker()}.table");
        $createdAt = DB::table($table)->where('email', $user->getEmailForPasswordReset())->value('created_at');

        if ($createdAt === null) {
            return null;
        }

        $expiresAt = now()->parse($createdAt)->addMinutes($purpose->lifetimeInMinutes())->toImmutable();

        return $expiresAt->isFuture() ? $expiresAt : null;
    }

    /**
     * The link, always built from APP_URL: a forged Host header must not decide
     * where a token is sent.
     */
    public function url(User $user, AccountLinkPurpose $purpose, #[SensitiveParameter] string $token): string
    {
        return rtrim(config()->string('app.url'), '/')
            .route($purpose->openRoute(), ['userId' => $user->id, 'token' => $token], absolute: false);
    }

    private function issue(User $user, AccountLinkPurpose $purpose): string
    {
        return DB::transaction(function () use ($user, $purpose): string {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);

            $this->demo->assertAccountChangeable($locked);

            if (! $this->eligible($locked, $purpose)) {
                throw new UserAdministrationException(match (true) {
                    ! $locked->isActive() => 'Účet je deaktivovaný.',
                    $purpose === AccountLinkPurpose::Invitation => 'Účet už je aktivovaný.',
                    default => 'Účet ještě nebyl aktivován, pošlete mu pozvánku.',
                });
            }

            $this->revoke($locked);
            $locked->forceFill(['account_link_handed_over' => false])->save();
            $user->forceFill(['account_link_handed_over' => false])->syncOriginalAttribute('account_link_handed_over');

            return $this->tokens($purpose)->create($locked);
        }, 3);
    }

    private function mail(User $user, AccountLinkPurpose $purpose, #[SensitiveParameter] string $token, bool $forced, ?string $organizationName): AccountMailStatus
    {
        $status = AccountMailStatus::Unavailable;

        if (MailDelivery::available()) {
            try {
                // Never queued: the token must not be written to the jobs table.
                $user->notifyNow(new AccountLinkNotification($purpose, $this->url($user, $purpose, $token), $forced, $organizationName));
                $status = AccountMailStatus::Sent;
            } catch (Throwable $e) {
                // Only the class: transport messages may quote the e-mail, link included.
                Log::warning('Account e-mail could not be sent.', ['user_id' => $user->id, 'exception' => $e::class]);
                $status = AccountMailStatus::Failed;
            }
        }

        $user->forceFill(['account_mail_status' => $status, 'account_mail_at' => now()])->save();

        return $status;
    }

    private function markHandedOver(User $user): void
    {
        $user->forceFill(['account_link_handed_over' => true])->save();
    }

    private function eligible(User $user, AccountLinkPurpose $purpose): bool
    {
        return $user->isActive()
            && ! $this->demo->protects($user)
            && $user->activation_pending === ($purpose === AccountLinkPurpose::Invitation);
    }

    private function tokens(AccountLinkPurpose $purpose): TokenRepositoryInterface
    {
        /** @var PasswordBroker $broker */
        $broker = Password::broker($purpose->broker());

        return $broker->getRepository();
    }
}
