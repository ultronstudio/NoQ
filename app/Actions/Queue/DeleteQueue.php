<?php

namespace App\Actions\Queue;

use App\Exceptions\Queue\QueueAdministrationException;
use App\Models\VirtualQueue;
use Illuminate\Support\Facades\DB;

/**
 * Permanently deletes a queue, but only one that was never operated: a queue
 * with any run keeps its history and can only be archived.
 */
final class DeleteQueue
{
    public function __invoke(VirtualQueue $virtualQueue): void
    {
        DB::transaction(function () use ($virtualQueue) {
            $locked = VirtualQueue::query()->whereKey($virtualQueue->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->sessions()->exists()) {
                throw QueueAdministrationException::because('Fronta má provozní historii, proto ji nelze trvale odstranit. Můžete ji archivovat.');
            }

            $locked->delete();
        });
    }
}
