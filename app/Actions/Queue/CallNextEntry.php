<?php

namespace App\Actions\Queue;

use App\Actions\Queue\Concerns\TransitionsQueueEntryStatus;
use App\Enums\QueueEntryStatus;
use App\Enums\QueueSessionStatus;
use App\Enums\StatusChangeActor;
use App\Exceptions\Queue\InvalidServicePointException;
use App\Exceptions\Queue\NoWaitingQueueEntriesException;
use App\Exceptions\Queue\QueueSessionStateException;
use App\Models\QueueEntry;
use App\Models\QueueSession;
use App\Models\ServicePoint;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Calls a waiting entry of a QueueSession, chosen by the queue's dispatch
 * strategy, optionally to a service point.
 *
 * Choosing the service point and choosing the entry happen under one lock on
 * the session row, so concurrent operators can neither receive the same
 * entry nor put two entries on one counter.
 */
final class CallNextEntry
{
    use TransitionsQueueEntryStatus;

    /**
     * @param  ServicePoint|null  $servicePoint  A specific counter.
     * @param  int|null  $entryId  Entry picked by the operator (manual strategy).
     * @param  Collection<int, ServicePoint>|null  $candidates  Counters to choose from when none is given.
     */
    public function __invoke(
        QueueSession $session,
        ?User $operator = null,
        ?ServicePoint $servicePoint = null,
        ?int $entryId = null,
        ?Collection $candidates = null,
    ): QueueEntry {
        return DB::transaction(function () use ($session, $operator, $servicePoint, $entryId, $candidates) {
            $locked = QueueSession::query()->whereKey($session->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === QueueSessionStatus::Closed) {
                throw QueueSessionStateException::alreadyClosed($locked);
            }

            if (! $locked->virtualQueue->organization->isOperational()) {
                throw QueueSessionStateException::organizationInactive($locked->virtualQueue);
            }

            // A visitor who never showed up must not keep a counter busy.
            (new ExpireCalledEntries)($locked);

            if ($candidates !== null) {
                $servicePoint = (new SelectServicePointToCall)(
                    $locked,
                    ServicePoint::query()->whereKey($candidates->pluck('id')->all())
                        ->where('virtual_queue_id', $locked->virtual_queue_id)
                        ->get()
                        ->toBase(),
                ) ?? throw InvalidServicePointException::noneFree();
            }

            if ($servicePoint !== null) {
                $servicePoint = $this->usableServicePoint($servicePoint, $locked);
            }

            $next = $locked->virtualQueue->service_strategy->dispatcher()->pick($locked, $entryId);

            if ($next === null) {
                throw NoWaitingQueueEntriesException::forSession($locked);
            }

            return $this->transition(
                entry: $next,
                to: QueueEntryStatus::Called,
                actor: StatusChangeActor::Operator,
                changedBy: $operator,
                servicePoint: $servicePoint,
            );
        });
    }

    private function usableServicePoint(ServicePoint $servicePoint, QueueSession $session): ServicePoint
    {
        // Re-read under the lock: the caller's instance may be stale.
        $fresh = ServicePoint::query()->whereKey($servicePoint->getKey())->firstOrFail();

        if ($fresh->virtual_queue_id !== $session->virtual_queue_id) {
            throw InvalidServicePointException::notInQueue($fresh, $session);
        }

        if (! $fresh->is_active || $fresh->archived_at !== null) {
            throw InvalidServicePointException::inactive($fresh);
        }

        if (! ServicePoint::query()->available()->whereKey($fresh->getKey())->exists()) {
            throw InvalidServicePointException::unstaffed($fresh);
        }

        $occupied = $session->entries()
            ->whereIn('status', QueueEntryStatus::occupying())
            ->where('service_point_id', $fresh->getKey())
            ->exists();

        if ($occupied) {
            throw InvalidServicePointException::occupied($fresh);
        }

        return $fresh;
    }
}
