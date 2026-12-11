<?php

namespace App\Enums;

use App\Queue\Dispatch\DispatchStrategy;
use App\Queue\Dispatch\FifoStrategy;
use App\Queue\Dispatch\ManualStrategy;

/**
 * How the next visitor is chosen. A new rule (priorities, service types, ...)
 * is added as a new case with its own App\Queue\Dispatch\DispatchStrategy.
 */
enum ServiceStrategy: string
{
    case Fifo = 'fifo';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Fifo => 'Podle pořadí příchodu (FIFO)',
            self::Manual => 'Obsluha vybírá lístek ručně',
        };
    }

    public function dispatcher(): DispatchStrategy
    {
        return match ($this) {
            self::Fifo => new FifoStrategy,
            self::Manual => new ManualStrategy,
        };
    }
}
