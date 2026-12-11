<?php

namespace App\Console\Commands;

use App\Actions\Users\AccountLinks;
use App\Actions\Users\UserAdministration;
use App\Enums\AccountLinkPurpose;
use App\Exceptions\UserAdministrationException;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Account recovery that needs server access instead of a working SMTP server.
 */
class ResetPassword extends Command
{
    protected $signature = 'noq:reset-password {email}
        {--activate : Also reactivate a deactivated account}
        {--link : Print a one-time link instead of a temporary password}';

    protected $description = 'Emergency access recovery for an account';

    public function handle(UserAdministration $users, AccountLinks $links): int
    {
        $user = User::query()->where('email', Str::lower((string) $this->argument('email')))->first();

        if ($user === null) {
            $this->error('Účet s tímto e-mailem neexistuje.');

            return self::FAILURE;
        }

        try {
            if ($this->option('activate')) {
                $users->activate($user);
            }

            if ($this->option('link')) {
                $purpose = $user->activation_pending ? AccountLinkPurpose::Invitation : AccountLinkPurpose::PasswordReset;

                if ($purpose === AccountLinkPurpose::PasswordReset) {
                    $users->forcePasswordReset($user);
                }

                $this->info("Jednorázový odkaz pro {$user->email} (zobrazí se jen teď): ".$links->handOver($user, $purpose));
            } else {
                $password = $users->resetPassword($user);
                $this->info("Dočasné heslo pro {$user->email} (zobrazí se jen teď): {$password}");
            }
        } catch (UserAdministrationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
