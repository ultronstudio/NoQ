<?php

namespace App\Exceptions\Queue;

use RuntimeException;

/**
 * Base type for all queue domain invariant violations, so callers can
 * catch every such failure with a single type if they need to.
 *
 * The exception message is for logs; userMessage() is safe to show in the UI.
 */
abstract class QueueDomainException extends RuntimeException
{
    public function __construct(string $message, private readonly string $userMessage = 'Operaci se nepodařilo provést.')
    {
        parent::__construct($message);
    }

    public function userMessage(): string
    {
        return $this->userMessage;
    }
}
