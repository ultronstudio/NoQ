<?php

namespace App\Exceptions\Queue;

use App\Models\QueueSession;
use App\Models\ServicePoint;

/**
 * Raised when a ServicePoint cannot be used or changed in the requested way.
 */
final class InvalidServicePointException extends QueueDomainException
{
    public static function notInQueue(ServicePoint $servicePoint, QueueSession $session): self
    {
        return new self(
            "Service point [{$servicePoint->getKey()}] does not belong to the same virtual queue as session [{$session->getKey()}].",
            'Obslužné místo nepatří k této frontě.',
        );
    }

    public static function inactive(ServicePoint $servicePoint): self
    {
        return new self("Service point [{$servicePoint->getKey()}] is not active.", 'Obslužné místo není aktivní.');
    }

    public static function unstaffed(ServicePoint $servicePoint): self
    {
        return new self("Service point [{$servicePoint->getKey()}] has no active worker.", 'Obslužné místo nemá pracovníka.');
    }

    public static function occupied(ServicePoint $servicePoint): self
    {
        return new self("Service point [{$servicePoint->getKey()}] is serving an entry.", 'Obslužné místo právě někoho obsluhuje. Nejprve lístek vyřiďte.');
    }

    public static function noneFree(): self
    {
        return new self('No free service point is available.', 'Žádná přepážka s pracovníkem není volná.');
    }

    public static function hasHistory(ServicePoint $servicePoint): self
    {
        return new self("Service point [{$servicePoint->getKey()}] has history.", 'Obslužné místo má provozní historii. Místo odstranění ho archivujte.');
    }
}
