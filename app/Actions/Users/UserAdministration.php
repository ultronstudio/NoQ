<?php

namespace App\Actions\Users;

use App\Exceptions\UserAdministrationException;
use App\Models\User;
use App\Support\DemoGuard;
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
 * No e-mail is needed: new and reset accounts get a temporary password that
 * is shown once and must be changed at the first login.
 */
final class UserAdministration
{
    public function __construct(private readonly DemoGuard $demo) {}

    /**
     * @return array{0: User, 1: string} The account and its temporary password.
     */
    public function create(string $name, string $email): array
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

        $user->forceFill(['name' => trim($name), 'email' => Str::lower(trim($email))])->save();
    }

    public function resetPassword(User $user): string
    {
        $this->demo->assertAccountChangeable($user);

        $password = $this->temporaryPassword();

        $user->forceFill([
            'password' => $password,
            'must_change_password' => true,
            'remember_token' => Str::random(60),
        ])->save();

        $this->endSessions($user);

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
    }

    public function deactivate(User $user, ?User $actor): void
    {
        $this->demo->assertAccountChangeable($user);
        $this->assertNotSelf($user, $actor);

        DB::transaction(function () use ($user): void {
            $this->assertNotLastSuperAdmin($user);

            $user->forceFill(['deactivated_at' => now(), 'remember_token' => Str::random(60)])->save();
            $this->endSessions($user);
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

            $this->endSessions($user);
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
        $activeAdmins = User::query()
            ->where('is_super_admin', true)
            ->whereNull('deactivated_at')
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

    private function endSessions(User $user): void
    {
        // Other drivers are covered by the AuthenticateSession and EnsureAccountIsActive middleware.
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config()->string('session.table'))
                ->where('user_id', $user->id)
                ->delete();
        }
    }

    private function temporaryPassword(): string
    {
        return Str::password(16);
    }
}
