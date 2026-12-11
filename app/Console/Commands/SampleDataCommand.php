<?php

namespace App\Console\Commands;

use App\Actions\Users\UserAdministration;
use App\Enums\Instance;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\VirtualQueue;
use App\Support\Demo\SampleData;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SampleDataCommand extends Command
{
    protected $signature = 'noq:sample-data';

    protected $description = 'Add fictitious queues and staff accounts (local and staging instances only, never destructive)';

    public function handle(UserAdministration $users, SampleData $sampleData): int
    {
        if (! Instance::allowsSampleData()) {
            $this->error('Ukázková data lze vytvořit jen s NOQ_INSTANCE=local nebo staging.');

            return self::FAILURE;
        }

        if (VirtualQueue::query()->where('public_id', SampleData::OFFICE_PUBLIC_ID)->exists()) {
            $this->warn('Ukázková data už existují, nic se nezměnilo.');

            return self::SUCCESS;
        }

        $accounts = DB::transaction(function () use ($users, $sampleData): array {
            $accounts = [
                $users->createWithTemporaryPassword('Ukázkový vlastník', 'vlastnik@noq.example'),
                $users->createWithTemporaryPassword('Ukázkový vedoucí', 'vedouci@noq.example'),
                $users->createWithTemporaryPassword('Ukázkový pracovník', 'prepazka@noq.example'),
            ];

            $organization = Organization::query()->firstOrCreate(['slug' => 'default'], ['name' => 'Výchozí organizace']);

            foreach ($accounts as [$user]) {
                Membership::create(['organization_id' => $organization->id, 'user_id' => $user->id]);
            }

            $sampleData->create($organization, $accounts[0][0], $accounts[1][0], $accounts[2][0]);

            return $accounts;
        });

        $this->info('Ukázková data byla vytvořena. Dočasná hesla (zobrazí se jen teď):');
        $this->table(['E-mail', 'Dočasné heslo'], array_map(fn (array $account) => [$account[0]->email, $account[1]], $accounts));

        return self::SUCCESS;
    }
}
