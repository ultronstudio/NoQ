<?php

namespace App\Actions\Queue;

use App\Actions\Queue\Concerns\TransitionsQueueEntryStatus;
use App\Enums\QueueEntryStatus;
use App\Enums\QueueSessionStatus;
use App\Enums\StatusChangeActor;
use App\Exceptions\Queue\QueueDomainException;
use App\Models\QueueEntry;
use App\Models\QueueSession;

/**
 * Marks visitors who did not arrive in time as no-shows (actor: system),
 * which frees their service point. Idempotent: run by the scheduler and
 * lazily by the pages, so it works without cron.
 */
final class ExpireCalledEntries
{
    use TransitionsQueueEntryStatus;

    public function __invoke(?QueueSession $session = null): int
    {
        $deadline = now()->subMinutes(config()->integer('noq.no_show.automatic_after_minutes'));
        $expired = 0;

        $overdue = QueueEntry::query()
            ->where('status', QueueEntryStatus::Called)
            ->when($session !== null, fn ($query) => $query->where('queue_session_id', $session->id))
            ->whereHas('session', fn ($query) => $query->where('status', '!=', QueueSessionStatus::Closed))
            ->whereHas('statusChanges', fn ($query) => $query
                ->where('to_status', QueueEntryStatus::Called)
                ->where('created_at', '<=', $deadline))
            ->get();

        foreach ($overdue as $entry) {
            try {
                $this->transition($entry, QueueEntryStatus::NoShow, StatusChangeActor::System);
                $expired++;
            } catch (QueueDomainException) {
                // The operator acted on it in the same instant.
            }
        }

        return $expired;
    }
}
