<?php

namespace App\Actions\Queue;

use App\Actions\Queue\Concerns\TransitionsQueueEntryStatus;
use App\Enums\QueueEntryStatus;
use App\Enums\QueueSessionStatus;
use App\Enums\StatusChangeActor;
use App\Exceptions\Queue\QueueSessionStateException;
use App\Models\QueueSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Closes a QueueSession for good. Closed sessions are terminal and
 * cannot be reopened, paused, or resumed.
 *
 * Nobody may be left in limbo: visitors still being served have to be
 * resolved first, and everyone still waiting is cancelled with a history
 * record saying so.
 */
final class CloseQueueSession
{
    use TransitionsQueueEntryStatus;

    /**
     * @param  User|null  $closedBy  Null when the queue schedule closes the run.
     */
    public function __invoke(QueueSession $session, ?User $closedBy, ?string $reason = null): QueueSession
    {
        return DB::transaction(function () use ($session, $closedBy, $reason) {
            $locked = QueueSession::query()->whereKey($session->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === QueueSessionStatus::Closed) {
                throw QueueSessionStateException::alreadyClosed($locked);
            }

            (new ExpireCalledEntries)($locked);

            if ($locked->entries()->whereIn('status', QueueEntryStatus::occupying())->exists()) {
                throw QueueSessionStateException::calledEntriesPending($locked);
            }

            foreach ($locked->entries()->where('status', QueueEntryStatus::Waiting)->orderBy('number')->get() as $entry) {
                $this->transition(
                    entry: $entry,
                    to: QueueEntryStatus::Cancelled,
                    actor: StatusChangeActor::System,
                    changedBy: $closedBy,
                    reason: $reason,
                );
            }

            $locked->update([
                'status' => QueueSessionStatus::Closed,
                'closed_at' => now(),
                'closed_by_user_id' => $closedBy?->getKey(),
            ]);

            return $locked;
        });
    }
}
