<?php

namespace App\Actions\Queue;

use App\Actions\Queue\Concerns\TransitionsQueueEntryStatus;
use App\Enums\QueueEntryStatus;
use App\Enums\StatusChangeActor;
use App\Exceptions\Queue\InvalidQueueEntryTransitionException;
use App\Models\QueueEntry;
use App\Models\User;

/**
 * An operator gives up on a called visitor. Allowed only after the visitor
 * has had a fair time to arrive; see ExpireCalledEntries for the automatic one.
 */
final class MarkEntryNoShow
{
    use TransitionsQueueEntryStatus;

    public function __invoke(QueueEntry $entry, ?User $operator = null, ?string $reason = null): QueueEntry
    {
        $fresh = QueueEntry::query()->with('call')->whereKey($entry->getKey())->firstOrFail();
        $allowedFrom = $fresh->noShowAllowedAt();

        if ($fresh->status === QueueEntryStatus::Called && $allowedFrom !== null && $allowedFrom > now()) {
            throw InvalidQueueEntryTransitionException::tooEarlyForNoShow();
        }

        return $this->transition(
            entry: $entry,
            to: QueueEntryStatus::NoShow,
            actor: StatusChangeActor::Operator,
            changedBy: $operator,
            reason: $reason,
        );
    }
}
