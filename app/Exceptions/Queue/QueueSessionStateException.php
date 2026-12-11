<?php

namespace App\Exceptions\Queue;

use App\Models\QueueSession;
use App\Models\VirtualQueue;

/**
 * Raised when a QueueSession lifecycle action is attempted from a status
 * that does not allow it (open/pause/resume/close/join).
 */
final class QueueSessionStateException extends QueueDomainException
{
    public static function alreadyActive(VirtualQueue $virtualQueue): self
    {
        return new self("Virtual queue [{$virtualQueue->getKey()}] already has an active session.", 'Fronta už má aktivní provozní běh.');
    }

    public static function notOpen(QueueSession $session): self
    {
        return new self("Queue session [{$session->getKey()}] is not open (status: {$session->status->value}).", 'Fronta momentálně nepřijímá nové návštěvníky.');
    }

    public static function cannotPause(QueueSession $session): self
    {
        return new self("Queue session [{$session->getKey()}] cannot be paused from status [{$session->status->value}].", 'Tento běh nelze pozastavit.');
    }

    public static function cannotResume(QueueSession $session): self
    {
        return new self("Queue session [{$session->getKey()}] cannot be resumed from status [{$session->status->value}].", 'Tento běh nelze obnovit.');
    }

    public static function alreadyClosed(QueueSession $session): self
    {
        return new self("Queue session [{$session->getKey()}] is already closed and cannot be reopened.", 'Tento běh už je uzavřený.');
    }

    public static function full(QueueSession $session, int $maxWaiting): self
    {
        return new self("Queue session [{$session->getKey()}] already has {$maxWaiting} waiting entries (its configured maximum).", 'Fronta je aktuálně plná, zkuste to prosím později.');
    }

    public static function calledEntriesPending(QueueSession $session): self
    {
        return new self("Queue session [{$session->getKey()}] still has called entries.", 'Nejprve dokončete nebo zrušte právě obsluhované lístky.');
    }

    public static function archived(VirtualQueue $virtualQueue): self
    {
        return new self("Virtual queue [{$virtualQueue->getKey()}] is archived.", 'Fronta je archivovaná.');
    }

    public static function oneTimeAlreadyUsed(VirtualQueue $virtualQueue): self
    {
        return new self("One-time virtual queue [{$virtualQueue->getKey()}] has already had its run.", 'Jednorázová fronta už svůj provozní běh měla. Pro další běh ji změňte na opakovanou.');
    }

    public static function ended(VirtualQueue $virtualQueue): self
    {
        return new self("One-time virtual queue [{$virtualQueue->getKey()}] has ended.", 'Termín jednorázového provozu už skončil.');
    }

    public static function organizationInactive(VirtualQueue $virtualQueue): self
    {
        return new self("Organization of virtual queue [{$virtualQueue->getKey()}] is not operational.", 'Provoz této organizace je pozastavený.');
    }

    public static function outsideHours(VirtualQueue $virtualQueue): self
    {
        return new self("Virtual queue [{$virtualQueue->getKey()}] is outside its opening hours.", 'Fronta je mimo provozní dobu.');
    }
}
