<?php

namespace App\Enums;

/**
 * What happened to the last invitation or password e-mail of an account.
 */
enum AccountMailStatus: string
{
    case Sent = 'sent';
    case Failed = 'failed';
    case Unavailable = 'unavailable';

    public function label(): string
    {
        return match ($this) {
            self::Sent => 'E-mail byl předán k odeslání.',
            self::Failed => 'E-mail se nepodařilo odeslat. Zkuste to znovu nebo předejte odkaz ručně.',
            self::Unavailable => 'Tato instalace e-maily neodesílá. Odkaz je třeba předat ručně.',
        };
    }
}
