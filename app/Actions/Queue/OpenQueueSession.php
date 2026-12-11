<?php

namespace App\Actions\Queue;

use App\Enums\NumberResetRule;
use App\Enums\QueueOperationMode;
use App\Enums\QueueSessionStatus;
use App\Exceptions\Queue\QueueSessionStateException;
use App\Models\QueueSession;
use App\Models\User;
use App\Models\VirtualQueue;
use App\Support\DemoGuard;
use Illuminate\Support\Facades\DB;

/**
 * Starts a new QueueSession for a VirtualQueue.
 *
 * Locks the VirtualQueue row so that two concurrent calls for the same
 * queue cannot both pass the "no active session yet" check: the second
 * transaction waits for the first to commit, then sees the session it
 * just created and fails the invariant below.
 */
final class OpenQueueSession
{
    /**
     * @param  User|null  $openedBy  Null when the queue schedule opens the run.
     */
    public function __invoke(VirtualQueue $virtualQueue, ?User $openedBy): QueueSession
    {
        return DB::transaction(function () use ($virtualQueue, $openedBy) {
            $locked = VirtualQueue::query()->whereKey($virtualQueue->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isArchived()) {
                throw QueueSessionStateException::archived($locked);
            }

            if (! $locked->organization->isOperational()) {
                throw QueueSessionStateException::organizationInactive($locked);
            }

            $hasActiveSession = $locked->sessions()
                ->whereIn('status', [QueueSessionStatus::Open, QueueSessionStatus::Paused])
                ->exists();

            if ($hasActiveSession) {
                throw QueueSessionStateException::alreadyActive($locked);
            }

            if ($locked->operation_mode === QueueOperationMode::OneTime) {
                if ($locked->sessions()->exists()) {
                    throw QueueSessionStateException::oneTimeAlreadyUsed($locked);
                }

                if ($locked->ends_at !== null && $locked->ends_at <= now()) {
                    throw QueueSessionStateException::ended($locked);
                }
            }

            app(DemoGuard::class)->assertSessionAllowed($locked);

            return $locked->sessions()->create([
                'opened_by_user_id' => $openedBy?->getKey(),
                'status' => QueueSessionStatus::Open,
                'next_number' => $this->firstNumberFor($locked),
                'ticket_prefix' => $locked->ticket_prefix,
                'opened_at' => now(),
            ]);
        });
    }

    private function firstNumberFor(VirtualQueue $virtualQueue): int
    {
        if ($virtualQueue->number_reset === NumberResetRule::PerSession) {
            return $virtualQueue->start_number;
        }

        $previous = $virtualQueue->sessions();

        if ($virtualQueue->number_reset === NumberResetRule::Daily) {
            $previous->where('opened_at', '>=', now()->setTimezone($virtualQueue->timezone)->startOfDay()->utc());
        }

        return max($virtualQueue->start_number, (int) $previous->max('next_number'));
    }
}
