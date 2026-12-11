<?php

namespace App\Exceptions\Queue;

use App\Models\QueueSession;

/**
 * Raised by CallNextEntry when a session has no entry that may be called.
 */
final class NoWaitingQueueEntriesException extends QueueDomainException
{
    public static function forSession(QueueSession $session): self
    {
        return new self("Queue session [{$session->getKey()}] has no waiting entries to call.", 'Nikdo nečeká.');
    }
}
