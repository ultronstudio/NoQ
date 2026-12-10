<?php

namespace App\Console\Commands;

use App\Actions\Users\UserAdministration;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CreateUser extends Command
{
    protected $signature = 'noq:create-user {email} {name}';

    protected $description = 'Create an account with a one-time temporary password';

    public function handle(UserAdministration $users): int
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

        [$user, $password] = $users->create($input['name'], $input['email']);

        $this->info("Účet {$user->email} byl vytvořen. Dočasné heslo (zobrazí se jen teď): {$password}");

        return self::SUCCESS;
    }
}
