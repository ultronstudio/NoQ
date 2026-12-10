<?php

namespace App\Queue\Dispatch;

use App\Enums\QueueEntryStatus;
use App\Models\QueueEntry;
use App\Models\QueueSession;

final class ManualStrategy implements DispatchStrategy
{
    public function pick(QueueSession $session, ?int $requestedEntryId): ?QueueEntry
    {
        if ($requestedEntryId === null) {
            return null;
        }

        return $session->entries()
            ->where('status', QueueEntryStatus::Waiting)
            ->whereKey($requestedEntryId)
            ->first();
    }

    public function position(QueueEntry $entry): ?int
    {
        return null;
    }

    public function requiresSelection(): bool
    {
        return true;
    }
}
