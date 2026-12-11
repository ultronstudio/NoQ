<?php

namespace App\Console\Commands;

use App\Actions\Users\AccountLinks;
use App\Actions\Users\UserAdministration;
use App\Enums\AccountLinkPurpose;
use App\Exceptions\UserAdministrationException;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CreateUser extends Command
{
    protected $signature = 'noq:create-user {email} {name} {--link : Print the invitation link even when it can be e-mailed}';

    protected $description = 'Create an account and invite its owner to set a password';

    public function handle(UserAdministration $users, AccountLinks $links): int
    {
        $input = ['email' => Str::lower((string) $this->argument('email')), 'name' => (string) $this->argument('name')];
        $validator = Validator::make($input, [
            'email' => ['required', 'email', 'max:255', 'unique:'.User::class.',email'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        try {
            $user = $users->invite($input['name'], $input['email']);
            $delivery = $this->option('link') ? null : $links->send($user, AccountLinkPurpose::Invitation, handOverIfUndelivered: true);
            $url = $delivery === null ? $links->handOver($user, AccountLinkPurpose::Invitation) : $delivery->url;
        } catch (UserAdministrationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Účet {$user->email} čeká na aktivaci.");

        if ($delivery !== null) {
            $this->line($delivery->status->label());
        }

        if ($url !== null) {
            $this->line("Jednorázový odkaz (zobrazí se jen teď): {$url}");
        }

        return self::SUCCESS;
    }
}
