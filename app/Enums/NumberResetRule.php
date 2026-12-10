<?php

namespace App\Enums;

/**
 * When ticket numbering starts again from VirtualQueue::start_number. The
 * rule is evaluated when a new run is opened, never in the middle of one.
 */
enum NumberResetRule: string
{
    case PerSession = 'per_session';
    case Daily = 'daily';
    case Never = 'never';

    public function label(): string
    {
        return match ($this) {
            self::PerSession => 'S každým novým provozním během',
            self::Daily => 'První běh v novém dni',
            self::Never => 'Nikdy (číslování pokračuje)',
        };
    }
}
