<?php

namespace App\Enums;

/**
 * Waiting -> Called (expected to arrive) -> Serving -> Completed.
 */
enum QueueEntryStatus: string
{
    case Waiting = 'waiting';
    case Called = 'called';
    case Serving = 'serving';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';

    /**
     * One-word badge text.
     */
    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Čeká',
            self::Called => 'Přivolán',
            self::Serving => 'Obsluhován',
            self::Completed => 'Obsloužen',
            self::Cancelled => 'Zrušen',
            self::NoShow => 'Nepřišel',
        };
    }

    /**
     * Statuses that keep a service point busy.
     *
     * @return list<self>
     */
    public static function occupying(): array
    {
        return [self::Called, self::Serving];
    }

    /**
     * Terminal statuses never allow a further transition.
     */
    public function isTerminal(): bool
    {
        return $this->allowedTransitions() === [];
    }

    /**
     * Statuses this status is allowed to transition into.
     * Called -> Waiting is intentionally not allowed yet.
     *
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Waiting => [self::Called, self::Cancelled],
            self::Called => [self::Serving, self::Cancelled, self::NoShow],
            self::Serving => [self::Completed, self::Cancelled],
            self::Completed, self::Cancelled, self::NoShow => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }
}
