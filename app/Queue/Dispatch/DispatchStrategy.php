<?php

namespace App\Queue\Dispatch;

use App\Models\QueueEntry;
use App\Models\QueueSession;

interface DispatchStrategy
{
    /**
     * Picks the waiting entry to be called. Runs while the caller holds the
     * session row lock, so the choice cannot be taken by anyone else.
     *
     * @param  int|null  $requestedEntryId  Entry the operator asked for, if any.
     */
    public function pick(QueueSession $session, ?int $requestedEntryId): ?QueueEntry;

    /**
     * 1-based position shown to the visitor, or null when the rule gives no
     * truthful order to show.
     */
    public function position(QueueEntry $entry): ?int;

    /**
     * Whether the operator chooses the entry instead of the system.
     */
    public function requiresSelection(): bool;
}
