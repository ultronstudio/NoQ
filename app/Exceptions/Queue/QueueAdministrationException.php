<?php

namespace App\Exceptions\Queue;

final class QueueAdministrationException extends QueueDomainException
{
    public static function because(string $userMessage): self
    {
        return new self($userMessage, $userMessage);
    }
}
