<?php

namespace Database\Seeders;

use App\Actions\Access\AssignRole;
use App\Actions\Queue\CallNextEntry;
use App\Actions\Queue\CompleteEntry;
use App\Actions\Queue\JoinQueue;
use App\Actions\Queue\OpenQueueSession;
use App\Actions\Queue\StartServingEntry;
use App\Enums\Instance;
use App\Enums\Role;
use App\Models\ServicePoint;
use App\Models\User;
use App\Models\VirtualQueue;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // This account has a trivial public password: never create it on a reachable server.
        if (! app()->environment('local', 'testing') || Instance::isPublicDeployment()) {
            $this->command?->warn('Vývojový seeder lze spustit jen lokálně. Pro staging použijte noq:sample-data.');

            return;
        }

        $this->seedDemoQueue();
    }

    /**
     * A small, deterministic virtual queue with a realistic mix of entry
     * statuses, built through the real domain actions so its status
     * history is always consistent with the current state.
     */
    private function seedDemoQueue(): void
    {
        $operator = User::query()->where('email', 'demo@noq.local')->first();

        if ($operator !== null) {
            return;
        }

        $operator = User::factory()->create([
            'name' => 'Demo operátor',
            'email' => 'demo@noq.local',
            'password' => bcrypt('demo'),
        ]);

        $virtualQueue = VirtualQueue::factory()->for($operator)->create([
            'name' => 'Studijní oddělení',
            'description' => 'Podání žádostí a konzultace ke studiu.',
        ]);

        $counterOne = ServicePoint::factory()->for($virtualQueue)->create([
            'name' => 'Přepážka 1',
            'sort_order' => 1,
        ]);

        $counterTwo = ServicePoint::factory()->for($virtualQueue)->create([
            'name' => 'Přepážka 2',
            'sort_order' => 2,
        ]);

        // A call needs a worker at the counter, and nobody can work two at once.
        foreach ([[$operator, $counterOne], [User::factory()->create(['name' => 'Demo pracovník', 'password' => Str::password(32)]), $counterTwo]] as [$worker, $counter]) {
            (new AssignRole)($virtualQueue, $worker, Role::ServicePointWorker, $counter->id);
        }

        $session = (new OpenQueueSession)($virtualQueue, $operator);

        $joinQueue = new JoinQueue;
        $callNextEntry = new CallNextEntry;
        $startServing = new StartServingEntry;
        $completeEntry = new CompleteEntry;

        for ($i = 0; $i < 6; $i++) {
            $joinQueue($session);
        }

        // #1 and #2: called at counter 1 and completed.
        $completeEntry($startServing($callNextEntry($session, $operator, $counterOne), $operator), $operator);
        $completeEntry($startServing($callNextEntry($session, $operator, $counterOne), $operator), $operator);

        // #3: called at counter 2, left waiting for the visitor to arrive.
        $callNextEntry($session, $operator, $counterTwo);

        // #4, #5, #6 remain Waiting.
    }
}
