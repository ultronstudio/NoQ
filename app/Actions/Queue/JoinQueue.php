<?php

namespace App\Actions\Queue;

use App\Enums\QueueEntryStatus;
use App\Enums\QueueSessionStatus;
use App\Enums\StatusChangeActor;
use App\Exceptions\Queue\QueueSessionStateException;
use App\Models\QueueEntry;
use App\Models\QueueEntryStatusChange;
use App\Models\QueueSession;
use App\Support\DemoGuard;
use App\Support\Queue\TrackingToken;
use Illuminate\Support\Facades\DB;

/**
 * Lets an anonymous visitor join an open QueueSession.
 *
 * The ticket number comes from QueueSession::next_number rather than
 * MAX(number) + 1: the session row is locked for update inside the
 * transaction, so two concurrent joins are serialized and can never
 * receive the same number. The same lock makes the capacity check and the
 * idempotency check race-free.
 *
 * Passing the visitor's token makes the call idempotent: repeating it while
 * the ticket is still active returns that ticket instead of a new one.
 */
final class JoinQueue
{
    public function __invoke(QueueSession $session, ?string $rawToken = null): JoinQueueResult
    {
        return DB::transaction(function () use ($session, $rawToken) {
            $locked = QueueSession::query()->whereKey($session->getKey())->lockForUpdate()->firstOrFail();

            $token = $rawToken !== null && TrackingToken::isWellFormed($rawToken)
                ? TrackingToken::fromRaw($rawToken)
                : TrackingToken::generate();

            while (($existing = QueueEntry::query()->where('tracking_token_hash', $token->hash)->first()) !== null) {
                if ($existing->queue_session_id === $locked->id && ! $existing->status->isTerminal()
                    && $locked->status !== QueueSessionStatus::Closed) {
                    return new JoinQueueResult($existing, $token->raw, created: false);
                }

                $token = $token->successor();
            }

            $virtualQueue = $locked->virtualQueue()->with('openingHours')->firstOrFail();

            if ($virtualQueue->isArchived()) {
                throw QueueSessionStateException::archived($virtualQueue);
            }

            if (! $virtualQueue->organization->isOperational()) {
                throw QueueSessionStateException::organizationInactive($virtualQueue);
            }

            if ($locked->status !== QueueSessionStatus::Open) {
                throw QueueSessionStateException::notOpen($locked);
            }

            if (! $virtualQueue->schedule()->isOpenAt(now())) {
                throw QueueSessionStateException::outsideHours($virtualQueue);
            }

            $maxWaiting = $virtualQueue->max_waiting;

            if ($maxWaiting !== null) {
                $waitingCount = $locked->entries()->where('status', QueueEntryStatus::Waiting)->count();

                if ($waitingCount >= $maxWaiting) {
                    throw QueueSessionStateException::full($locked, $maxWaiting);
                }
            }

            app(DemoGuard::class)->assertTicketAllowed($locked);

            $number = $locked->next_number;
            $locked->update(['next_number' => $number + 1]);

            $entry = $locked->entries()->create([
                'tracking_token_hash' => $token->hash,
                'number' => $number,
                'status' => QueueEntryStatus::Waiting,
            ]);

            QueueEntryStatusChange::create([
                'queue_entry_id' => $entry->getKey(),
                'from_status' => null,
                'to_status' => QueueEntryStatus::Waiting,
                'actor' => StatusChangeActor::Visitor,
            ]);

            return new JoinQueueResult($entry, $token->raw);
        });
    }
}
