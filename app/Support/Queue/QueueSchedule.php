<?php

namespace App\Support\Queue;

use App\Enums\QueueOperationMode;
use App\Models\VirtualQueue;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Answers every "is the queue available right now?" question from the
 * queue's configuration. Intervals are half-open: [from, to).
 *
 * A queue with no dates and no opening hours has no time restriction, which
 * is how queues behaved before time settings existed.
 */
final class QueueSchedule
{
    public function __construct(private readonly VirtualQueue $queue) {}

    public function isRestricted(): bool
    {
        if ($this->queue->operation_mode === QueueOperationMode::OneTime) {
            return $this->queue->starts_at !== null || $this->queue->ends_at !== null;
        }

        return $this->queue->openingHours->isNotEmpty();
    }

    public function isOpenAt(CarbonInterface $moment): bool
    {
        return ! $this->isRestricted() || $this->windowAt($moment) !== null;
    }

    /**
     * The restricted interval containing the moment, if there is one.
     *
     * @return array{from: CarbonImmutable|null, to: CarbonImmutable|null}|null
     */
    public function windowAt(CarbonInterface $moment): ?array
    {
        if ($this->queue->operation_mode === QueueOperationMode::OneTime) {
            $from = $this->queue->starts_at;
            $to = $this->queue->ends_at;

            if (($from === null && $to === null)
                || ($from !== null && $moment < $from)
                || ($to !== null && $moment >= $to)) {
                return null;
            }

            return ['from' => $from?->toImmutable(), 'to' => $to?->toImmutable()];
        }

        $window = $this->windowOn($this->local($moment));

        return $window !== null && $moment >= $window['from'] && $moment < $window['to'] ? $window : null;
    }

    public function lastWindowEndAtOrBefore(CarbonInterface $moment): ?CarbonImmutable
    {
        if ($this->queue->operation_mode === QueueOperationMode::OneTime) {
            $end = $this->queue->ends_at;

            return $end !== null && $end <= $moment ? $end->toImmutable() : null;
        }

        for ($daysBack = 0; $daysBack <= 7; $daysBack++) {
            $window = $this->windowOn($this->local($moment)->subDays($daysBack));

            if ($window !== null && $window['to'] <= $moment) {
                return $window['to'];
            }
        }

        return null;
    }

    public function nextOpeningAfter(CarbonInterface $moment): ?CarbonImmutable
    {
        if ($this->queue->operation_mode === QueueOperationMode::OneTime) {
            $start = $this->queue->starts_at;

            return $start !== null && $start > $moment ? $start->toImmutable()->setTimezone($this->queue->timezone) : null;
        }

        for ($daysAhead = 0; $daysAhead <= 7; $daysAhead++) {
            $window = $this->windowOn($this->local($moment)->addDays($daysAhead));

            if ($window !== null && $window['from'] > $moment) {
                return $window['from'];
            }
        }

        return null;
    }

    private function local(CarbonInterface $moment): CarbonImmutable
    {
        return $moment->toImmutable()->setTimezone($this->queue->timezone);
    }

    /**
     * @return array{from: CarbonImmutable, to: CarbonImmutable}|null
     */
    private function windowOn(CarbonImmutable $localDay): ?array
    {
        $hours = $this->queue->openingHours->firstWhere('weekday', $localDay->dayOfWeekIso);

        if ($hours === null) {
            return null;
        }

        return [
            'from' => $localDay->setTimeFromTimeString($hours->opens_at),
            'to' => $localDay->setTimeFromTimeString($hours->closes_at),
        ];
    }
}
