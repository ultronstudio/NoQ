<?php

namespace App\Actions\Queue;

use App\Actions\Queue\Concerns\TransitionsQueueEntryStatus;
use App\Enums\QueueEntryStatus;
use App\Enums\StatusChangeActor;
use App\Models\QueueEntry;
use App\Models\User;

/**
 * The called visitor has arrived at the service point.
 */
final class StartServingEntry
{
    use TransitionsQueueEntryStatus;

    public function __invoke(QueueEntry $entry, ?User $operator = null): QueueEntry
    {
        return $this->transition(
            entry: $entry,
            to: QueueEntryStatus::Serving,
            actor: StatusChangeActor::Operator,
            changedBy: $operator,
        );
    }
}
