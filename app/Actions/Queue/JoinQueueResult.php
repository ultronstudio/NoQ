<?php

namespace App\Actions\Queue;

use App\Models\QueueEntry;

/**
 * The result of joining a queue: the entry plus the raw tracking token that
 * gives access to it. The raw token is never persisted; the caller hands it
 * to the visitor in an encrypted httpOnly cookie.
 */
final readonly class JoinQueueResult
{
    public function __construct(
        public QueueEntry $entry,
        public string $trackingToken,
        public bool $created = true,
    ) {}
}
