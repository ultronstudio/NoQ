<?php

namespace App\Console\Commands;

use App\Actions\Users\UserAdministration;
use App\Exceptions\UserAdministrationException;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Account recovery that needs server access instead of a working SMTP server.
 */
class ResetPassword extends Command
{
    protected $signature = 'noq:reset-password {email} {--activate : Also reactivate a deactivated account}';

    protected $description = 'Set a one-time temporary password for an account';

    public function handle(UserAdministration $users): int
    {
        $user = User::query()->where('email', Str::lower((string) $this->argument('email')))->first();

        if ($user === null) {
            $this->error('Účet s tímto e-mailem neexistuje.');

            return self::FAILURE;
        }

        try {
            $password = $users->resetPassword($user);
        } catch (UserAdministrationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($this->option('activate')) {
            $users->activate($user);
        }

        $this->info("Dočasné heslo pro {$user->email} (zobrazí se jen teď): {$password}");

        return self::SUCCESS;
    }
}
