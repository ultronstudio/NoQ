<?php

namespace App\Actions\Queue;

use App\Enums\QueueEntryStatus;
use App\Enums\QueueSessionStatus;
use App\Exceptions\Queue\InvalidServicePointException;
use App\Exceptions\Queue\QueueAdministrationException;
use App\Models\ServicePoint;
use App\Models\VirtualQueue;
use App\Support\DemoGuard;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Every change to a queue's service points. Changes take the same locks as
 * calling a visitor (queue, then active session), so a counter cannot be
 * disabled in the instant somebody is being sent to it.
 */
final class ServicePointManager
{
    public function create(VirtualQueue $virtualQueue, string $name, ?string $location = null): ServicePoint
    {
        return $this->locked($virtualQueue, function (VirtualQueue $queue) use ($name, $location) {
            app(DemoGuard::class)->assertServicePointAllowed($queue);
            $this->assertNameIsFree($queue, $name);

            return $queue->servicePoints()->create([
                'name' => $name,
                'location' => $location,
                'sort_order' => (int) $queue->servicePoints()->max('sort_order') + 1,
                'is_active' => true,
            ]);
        });
    }

    public function update(ServicePoint $servicePoint, string $name, ?string $location): void
    {
        $this->locked($servicePoint->virtualQueue, function (VirtualQueue $queue) use ($servicePoint, $name, $location) {
            $this->assertNameIsFree($queue, $name, $servicePoint->id);
            $servicePoint->update(['name' => $name, 'location' => $location]);
        });
    }

    public function setActive(ServicePoint $servicePoint, bool $active): void
    {
        $this->locked($servicePoint->virtualQueue, function () use ($servicePoint, $active) {
            if ($active && $servicePoint->archived_at !== null) {
                throw QueueAdministrationException::because('Archivované místo nejprve obnovte.');
            }

            if (! $active) {
                $this->assertNotOccupied($servicePoint);
            }

            $servicePoint->update(['is_active' => $active]);
        });
    }

    public function archive(ServicePoint $servicePoint): void
    {
        $this->locked($servicePoint->virtualQueue, function () use ($servicePoint) {
            $this->assertNotOccupied($servicePoint);
            $servicePoint->update(['is_active' => false, 'archived_at' => now()]);
            // Its workers are free to be assigned elsewhere.
            $servicePoint->roleAssignments()->delete();
        });
    }

    public function restore(ServicePoint $servicePoint): void
    {
        $this->locked($servicePoint->virtualQueue, function () use ($servicePoint) {
            // Comes back inactive: putting it into service is a separate decision.
            $servicePoint->update(['archived_at' => null]);
        });
    }

    public function delete(ServicePoint $servicePoint): void
    {
        $this->locked($servicePoint->virtualQueue, function () use ($servicePoint) {
            if ($servicePoint->entries()->exists() || $servicePoint->statusChanges()->exists()) {
                throw InvalidServicePointException::hasHistory($servicePoint);
            }

            $servicePoint->delete();
        });
    }

    /**
     * Moves a point one step up (-1) or down (+1) in the display order.
     */
    public function move(ServicePoint $servicePoint, int $direction): void
    {
        $this->locked($servicePoint->virtualQueue, function (VirtualQueue $queue) use ($servicePoint, $direction) {
            $ordered = $queue->servicePoints()->whereNull('archived_at')->orderBy('sort_order')->orderBy('name')->get();
            $ids = array_values($ordered->modelKeys());
            $from = array_search($servicePoint->id, $ids, true);
            $to = $from === false ? null : $from + ($direction < 0 ? -1 : 1);

            if ($from === false || ! isset($ids[$to])) {
                throw QueueAdministrationException::because('Místo tímto směrem posunout nelze.');
            }

            [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];

            // Renumber everything: older rows may share a sort_order.
            foreach ($ids as $index => $id) {
                $queue->servicePoints()->whereKey($id)->update(['sort_order' => $index + 1]);
            }
        });
    }

    /**
     * @template T
     *
     * @param  Closure(VirtualQueue): T  $change
     * @return T
     */
    private function locked(VirtualQueue $virtualQueue, Closure $change): mixed
    {
        return DB::transaction(function () use ($virtualQueue, $change) {
            $queue = VirtualQueue::query()->whereKey($virtualQueue->getKey())->lockForUpdate()->firstOrFail();

            if ($queue->isArchived()) {
                throw QueueAdministrationException::because('Fronta je archivovaná, její nastavení nelze měnit.');
            }

            $queue->activeSession()->lockForUpdate()->first();

            return $change($queue);
        });
    }

    private function assertNotOccupied(ServicePoint $servicePoint): void
    {
        $occupied = $servicePoint->entries()
            ->whereIn('status', QueueEntryStatus::occupying())
            ->whereHas('session', fn ($query) => $query->where('status', '!=', QueueSessionStatus::Closed))
            ->exists();

        if ($occupied) {
            throw InvalidServicePointException::occupied($servicePoint);
        }
    }

    private function assertNameIsFree(VirtualQueue $queue, string $name, ?int $exceptId = null): void
    {
        if ($queue->servicePoints()->where('name', $name)->whereKeyNot($exceptId ?? 0)->exists()) {
            throw QueueAdministrationException::because('Obslužné místo s tímto názvem už ve frontě existuje (může být archivované).');
        }
    }
}
