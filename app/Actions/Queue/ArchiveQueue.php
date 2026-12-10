<?php

namespace App\Actions\Queue;

use App\Exceptions\Queue\QueueAdministrationException;
use App\Models\User;
use App\Models\VirtualQueue;
use Illuminate\Support\Facades\DB;

/**
 * Archives a queue without touching its history. A running session is only
 * closed when the caller explicitly asks for it.
 */
final class ArchiveQueue
{
    public function __invoke(VirtualQueue $virtualQueue, User $archivedBy, bool $closeActiveSession = false, ?string $reason = null): void
    {
        DB::transaction(function () use ($virtualQueue, $archivedBy, $closeActiveSession, $reason) {
            $locked = VirtualQueue::query()->whereKey($virtualQueue->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isArchived()) {
                return;
            }

            $active = $locked->activeSession()->first();

            if ($active !== null) {
                if (! $closeActiveSession) {
                    throw QueueAdministrationException::because('Fronta má aktivní provozní běh. Potvrďte jeho uzavření.');
                }

                (new CloseQueueSession)($active, $archivedBy, $reason);
            }

            $locked->forceFill(['archived_at' => now()])->save();
        });
    }
}
