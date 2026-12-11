<?php

namespace App\Queue\Dispatch;

use App\Enums\QueueEntryStatus;
use App\Models\QueueEntry;
use App\Models\QueueSession;

final class FifoStrategy implements DispatchStrategy
{
    public function pick(QueueSession $session, ?int $requestedEntryId): ?QueueEntry
    {
        $next = $session->entries()
            ->where('status', QueueEntryStatus::Waiting)
            ->orderBy('number')
            ->first();

        // Asking for any other ticket would be queue jumping.
        if ($requestedEntryId !== null && $next?->id !== $requestedEntryId) {
            return null;
        }

        return $next;
    }

    public function position(QueueEntry $entry): int
    {
        return $entry->position();
    }

    public function requiresSelection(): bool
    {
        return false;
    }
}
