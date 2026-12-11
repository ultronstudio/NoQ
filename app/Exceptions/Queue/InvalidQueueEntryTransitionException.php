<?php

namespace App\Exceptions\Queue;

use App\Enums\QueueEntryStatus;

/**
 * Raised when a QueueEntry status transition is not in its allowed set
 * (see App\Enums\QueueEntryStatus::allowedTransitions()).
 */
final class InvalidQueueEntryTransitionException extends QueueDomainException
{
    public static function fromTo(QueueEntryStatus $from, QueueEntryStatus $to): self
    {
        return new self("Cannot transition queue entry from [{$from->value}] to [{$to->value}].", 'Stav lístku se mezitím změnil.');
    }

    public static function tooEarlyForNoShow(): self
    {
        $minutes = config()->integer('noq.no_show.operator_after_minutes');

        return new self('The called visitor still has time to arrive.', "Nedostavení lze potvrdit nejdříve po {$minutes} minutách od přivolání.");
    }

    public static function servingCannotBeCancelledByVisitor(): self
    {
        return new self('A visitor cannot cancel an entry being served.', 'Obsluha už probíhá.');
    }

    public static function sessionClosed(): self
    {
        return new self('Cannot change an entry of a closed queue session.', 'Provozní běh už je uzavřený.');
    }
}
