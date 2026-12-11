<?php

namespace App\Actions\Users;

use App\Exceptions\UserAdministrationException;
use App\Models\User;
use App\Support\DemoGuard;
use App\Support\Sessions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every account change. Authorization (who may call this) is UserPolicy's
 * job; the invariants that must hold whoever asks live here:
 *
 * - there is always at least one active super admin,
 * - nobody removes their own access,
 * - accounts with history are deactivated, never deleted,
 * - demo accounts stay usable.
 *
 * People choose their own passwords through one-time links (see AccountLinks).
 * Temporary passwords remain only for the command line: emergency recovery and
 * sample data, where no administrator of the application is involved.
 */
final class UserAdministration
{
    public function __construct(
        private readonly DemoGuard $demo,
        private readonly AccountLinks $links,
    ) {}

    /**
     * A new account waiting for its owner to accept the invitation. Nobody
     * knows its password; sending the invitation is a separate step.
     */
    public function invite(string $name, string $email): User
    {
        $this->demo->assertUserAllowed();

        $user = new User;
        $user->forceFill([
            'name' => trim($name),
            'email' => Str::lower(trim($email)),
            'password' => Str::random(64),
            'activation_pending' => true,
        ])->save();

        return $user;
    }

    /**
     * Invalidates the outstanding invitation; the account stays inactive.
     */
    public function revokeInvitation(User $user): void
    {
        $this->demo->assertAccountChangeable($user);

        if (! $user->activation_pending) {
            throw new UserAdministrationException('Účet už je aktivovaný.');
        }

        DB::transaction(function () use ($user): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $this->links->revoke($user);
            $user->forceFill(['account_mail_status' => null, 'account_mail_at' => null])->save();
        });
    }

    /**
     * The old password stops working immediately and every session ends. The
     * caller then sends or hands over a reset link.
     */
    public function forcePasswordReset(User $user): void
    {
        $this->demo->assertAccountChangeable($user);

        if (! $user->isActive() || $user->activation_pending) {
            throw new UserAdministrationException('Reset hesla je možný jen u aktivovaného a nedeaktivovaného účtu.');
        }

        DB::transaction(function () use ($user): void {
            $this->assertNotLastSuperAdmin($user);

            $user->forceFill([
                'password' => Str::random(64),
                'password_reset_required' => true,
                'must_change_password' => false,
                'remember_token' => Str::random(60),
            ])->save();

            $this->links->revoke($user);
            Sessions::end($user);
        });
    }

    /**
     * Command line only (sample data).
     *
     * @return array{0: User, 1: string} The account and its temporary password.
     */
    public function createWithTemporaryPassword(string $name, string $email): array
    {
        $this->demo->assertUserAllowed();

        $password = $this->temporaryPassword();

        $user = new User;
        $user->forceFill([
            'name' => trim($name),
            'email' => Str::lower(trim($email)),
            'password' => $password,
            'must_change_password' => true,
        ])->save();

        return [$user, $password];
    }

    public function update(User $user, string $name, string $email): void
    {
        $this->demo->assertAccountChangeable($user);

        $email = Str::lower(trim($email));
        $changed = $email !== $user->email;

        DB::transaction(function () use ($user, $name, $email, $changed): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($changed) {
                // Links sent to the old address must not work for the new one.
                $this->links->revoke($user);
                $user->forceFill(['email_verified_at' => null, 'account_mail_status' => null, 'account_mail_at' => null]);
            }

            $user->forceFill(['name' => trim($name), 'email' => $email])->save();

            if ($changed) {
                $this->links->revoke($user);
            }
        });
    }

    /**
     * Emergency recovery from the command line: a temporary password that must
     * be changed at the first login.
     */
    public function resetPassword(User $user): string
    {
        $this->demo->assertAccountChangeable($user);

        $password = $this->temporaryPassword();

        $user->forceFill([
            'password' => $password,
            'must_change_password' => true,
            'activation_pending' => false,
            'password_reset_required' => false,
            'remember_token' => Str::random(60),
        ])->save();

        $this->links->revoke($user);
        Sessions::end($user);

        return $password;
    }

    public function changeOwnPassword(User $user, string $password): void
    {
        $this->demo->assertAccountChangeable($user);

        $user->forceFill([
            'password' => $password,
            'must_change_password' => false,
            'remember_token' => Str::random(60),
        ])->save();

        $this->links->revoke($user);
    }

    public function deactivate(User $user, ?User $actor): void
    {
        $this->demo->assertAccountChangeable($user);
        $this->assertNotSelf($user, $actor);

        DB::transaction(function () use ($user): void {
            $this->assertNotLastSuperAdmin($user);

            $user->forceFill(['deactivated_at' => now(), 'remember_token' => Str::random(60)])->save();
            $this->links->revoke($user);
            Sessions::end($user);
        });
    }

    public function activate(User $user): void
    {
        $user->forceFill(['deactivated_at' => null])->save();
    }

    public function delete(User $user, ?User $actor): void
    {
        $this->demo->assertAccountChangeable($user);
        $this->assertNotSelf($user, $actor);

        DB::transaction(function () use ($user): void {
            $this->assertNotLastSuperAdmin($user);

            if ($this->hasHistory($user)) {
                throw new UserAdministrationException('Účet vlastní fronty nebo má provozní historii, proto ho nelze odstranit. Deaktivujte ho.');
            }

            $this->links->revoke($user);
            Sessions::end($user);
            $user->delete();
        });
    }

    public function setSuperAdmin(User $user, bool $superAdmin, ?User $actor): void
    {
        $this->demo->assertAccountChangeable($user);

        if (! $superAdmin) {
            $this->assertNotSelf($user, $actor);
        } else {
            $this->demo->assertSuperAdminGrantable();

            if (! $user->isActive()) {
                throw new UserAdministrationException('Deaktivovanému účtu nelze přidělit oprávnění.');
            }

            if ($user->activation_pending) {
                throw new UserAdministrationException('Účet ještě nebyl aktivován.');
            }
        }

        DB::transaction(function () use ($user, $superAdmin): void {
            if (! $superAdmin) {
                $this->assertNotLastSuperAdmin($user);
            } else {
                // Any super admin, however created, closes first setup for good.
                DB::table('installation_state')->where('id', 1)->whereNull('completed_at')->update(['completed_at' => now()]);
            }

            $user->forceFill(['is_super_admin' => $superAdmin])->save();
        });
    }

    public function hasHistory(User $user): bool
    {
        return $user->virtualQueues()->exists()
            || $user->openedQueueSessions()->exists()
            || $user->closedQueueSessions()->exists()
            || $user->queueEntryStatusChanges()->exists();
    }

    /**
     * Must run inside a transaction: the lock serializes two admins removing
     * each other at the same moment.
     */
    private function assertNotLastSuperAdmin(User $user): void
    {
        // Only accounts that can really sign in keep the installation manageable.
        $activeAdmins = User::query()
            ->where('is_super_admin', true)
            ->whereNull('deactivated_at')
            ->where('activation_pending', false)
            ->where('password_reset_required', false)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');

        if ($activeAdmins->contains($user->id) && $activeAdmins->count() === 1) {
            throw new UserAdministrationException('Toto je poslední aktivní superadministrátor.');
        }
    }

    private function assertNotSelf(User $user, ?User $actor): void
    {
        if ($actor !== null && $actor->is($user)) {
            throw new UserAdministrationException('Tuto operaci nelze provést na vlastním účtu.');
        }
    }

    private function temporaryPassword(): string
    {
        return Str::password(16);
    }
}
