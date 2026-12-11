<?php

namespace App\Enums;

enum QueueOperationMode: string
{
    case Recurring = 'recurring';
    case OneTime = 'one_time';

    public function label(): string
    {
        return match ($this) {
            self::Recurring => 'Opakovaný provoz',
            self::OneTime => 'Jednorázový provoz',
        };
    }
}
