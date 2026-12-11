<?php

namespace App\Console\Commands;

use App\Actions\Users\AccountLinks;
use App\Actions\Users\UserAdministration;
use App\Enums\AccountLinkPurpose;
use App\Enums\OrganizationRole;
use App\Exceptions\UserAdministrationException;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CreateUser extends Command
{
    protected $signature = 'noq:create-user {email} {name}
        {--organization= : Slug of the organization; required when there are several}
        {--admin : Make the account an administrator of the organization}
        {--link : Print the invitation link even when it can be e-mailed}';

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

        $organization = $this->organization();

        if ($organization === null) {
            return self::FAILURE;
        }

        try {
            $user = $users->invite($input['name'], $input['email']);
            Membership::create([
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'role' => $this->option('admin') ? OrganizationRole::Admin : OrganizationRole::Member,
            ]);
            $delivery = $this->option('link') ? null : $links->send($user, AccountLinkPurpose::Invitation, handOverIfUndelivered: true);
            $url = $delivery === null ? $links->handOver($user, AccountLinkPurpose::Invitation) : $delivery->url;
        } catch (UserAdministrationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Účet {$user->email} v organizaci {$organization->name} čeká na aktivaci.");

        if ($delivery !== null) {
            $this->line($delivery->status->label());
        }

        if ($url !== null) {
            $this->line("Jednorázový odkaz (zobrazí se jen teď): {$url}");
        }

        return self::SUCCESS;
    }

    private function organization(): ?Organization
    {
        $slug = (string) $this->option('organization');

        if ($slug !== '') {
            $organization = Organization::query()->where('slug', $slug)->first();
        } elseif (Organization::query()->count() <= 1) {
            $organization = Organization::query()->first()
                ?? Organization::create(['name' => 'Výchozí organizace', 'slug' => 'default']);
        } else {
            $organization = null;
        }

        if ($organization === null) {
            $this->error('Zadejte existující organizaci přes --organization=<slug>: '
                .Organization::query()->orderBy('slug')->pluck('slug')->implode(', '));
        }

        return $organization;
    }
}
