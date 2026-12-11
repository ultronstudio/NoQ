<?php

namespace App\Console\Commands;

use App\Actions\Users\UserAdministration;
use App\Exceptions\UserAdministrationException;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Grants or revokes the super admin flag from the command line, for whoever
 * already has server access. It keeps the same invariants as the web
 * administration, including "never remove the last active super admin".
 */
class ManageSuperAdmin extends Command
{
    /**
     * @var string
     */
    protected $signature = 'noq:super-admin {email} {--revoke : Remove super admin instead of granting it}';

    /**
     * @var string
     */
    protected $description = 'Grant or revoke the super admin flag for a user by email';

    public function handle(UserAdministration $users): int
    {
        $email = Str::lower((string) $this->argument('email'));
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("Žádný uživatel s e-mailem [{$email}] neexistuje.");

            return self::FAILURE;
        }

        $revoke = (bool) $this->option('revoke');

        try {
            $users->setSuperAdmin($user, ! $revoke, actor: null);
        } catch (UserAdministrationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($revoke
            ? "Uživateli {$user->name} ({$user->email}) byla odebrána role super admina."
            : "Uživatel {$user->name} ({$user->email}) je nyní super admin.");

        return self::SUCCESS;
    }
}
