<?php

namespace App\Livewire\Public;

use App\Actions\Queue\CancelEntry;
use App\Actions\Queue\JoinQueue;
use App\Actions\Queue\SyncQueueSchedule;
use App\Enums\QueueEntryStatus;
use App\Exceptions\Queue\QueueDomainException;
use App\Models\QueueEntry;
use App\Models\VirtualQueue;
use App\Support\Queue\TicketCookie;
use App\Support\Queue\TrackingToken;
use App\Support\Reasons;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Public, unauthenticated entry point for a VirtualQueue reached via its
 * QR code / public link (public_id). Lets an anonymous visitor join the
 * queue and then watch their own ticket live — no account needed.
 *
 * The visitor is identified only by the raw tracking token in an encrypted
 * httpOnly cookie. It is read on the server on every request and is never a
 * component property, so it cannot end up in HTML or the Livewire snapshot.
 */
class QueueTicket extends Component
{
    #[Locked]
    public int $virtualQueueId;

    public function mount(VirtualQueue $virtualQueue): void
    {
        $this->virtualQueueId = $virtualQueue->id;
    }

    public function join(SyncQueueSchedule $sync): void
    {
        $virtualQueue = $this->virtualQueue();
        $sync($virtualQueue);
        $session = $virtualQueue->activeSession()->first();

        if ($virtualQueue->isArchived() || $session === null || ! $virtualQueue->organization->isOperational()) {
            $this->addError('join', 'Fronta momentálně nepřijímá nové návštěvníky.');

            return;
        }

        $token = $this->cookie()->read();

        if (! $this->withinRateLimit($token)) {
            $this->addError('join', 'Příliš mnoho pokusů. Zkuste to prosím za minutu.');

            return;
        }

        try {
            $result = (new JoinQueue)($session, $token);
        } catch (QueueDomainException $e) {
            $this->addError('join', $e->userMessage());

            return;
        }

        $this->cookie()->write($result->trackingToken);
    }

    public function cancel(string $reason = ''): void
    {
        $entry = $this->resolveEntry();

        if ($entry !== null && ! $entry->status->isTerminal()) {
            if (($reason = Reasons::clean($reason)) === null) {
                $this->addError('cancel', 'Vyberte nebo napište důvod (nejvýše 500 znaků).');

                return;
            }

            try {
                (new CancelEntry)($entry, reason: $reason);
            } catch (QueueDomainException $e) {
                $this->addError('cancel', $e->userMessage());

                return;
            }
        }

        $this->startOver();
    }

    /**
     * Leaves a finished ticket behind and returns to the entry screen.
     */
    public function startOver(): void
    {
        $token = $this->cookie()->read();
        $entry = $this->resolveEntry();

        if ($token !== null && $entry?->status->isTerminal()) {
            $this->cookie()->write(TrackingToken::fromRaw($token)->successor()->raw);
        }
    }

    private function withinRateLimit(?string $token): bool
    {
        $limits = [
            "noq:join:{$this->virtualQueueId}:address:".request()->ip() => config()->integer('noq.rate_limits.join_per_address'),
        ];

        if ($token !== null) {
            $limits["noq:join:{$this->virtualQueueId}:visitor:".TrackingToken::hash($token)] = config()->integer('noq.rate_limits.join_per_visitor');
        }

        foreach ($limits as $key => $maximum) {
            if (RateLimiter::tooManyAttempts($key, $maximum)) {
                return false;
            }
        }

        foreach (array_keys($limits) as $key) {
            RateLimiter::hit($key, 60);
        }

        return true;
    }

    /**
     * The visitor's ticket, only if it belongs to this queue and to its
     * current (or just finished) run.
     */
    private function resolveEntry(): ?QueueEntry
    {
        $token = $this->cookie()->read();

        if ($token === null) {
            return null;
        }

        $latestSessionId = $this->virtualQueue()->sessions()->max('id');

        return QueueEntry::query()
            ->where('tracking_token_hash', TrackingToken::hash($token))
            ->where('queue_session_id', $latestSessionId)
            ->with(['servicePoint', 'session', 'call'])
            ->first();
    }

    private function cookie(): TicketCookie
    {
        return new TicketCookie($this->virtualQueueId);
    }

    private function virtualQueue(): VirtualQueue
    {
        return VirtualQueue::query()->with('openingHours')->findOrFail($this->virtualQueueId);
    }

    public function render(SyncQueueSchedule $sync): View
    {
        $virtualQueue = $this->virtualQueue();
        $sync($virtualQueue);

        $session = $virtualQueue->activeSession()->first();
        $entry = $this->resolveEntry();
        $schedule = $virtualQueue->schedule();
        $waiting = $session?->entries()->where('status', QueueEntryStatus::Waiting)->count() ?? 0;

        return view('livewire.public.queue-ticket', [
            'virtualQueue' => $virtualQueue,
            // Only what the public may know: the name, the logo and whether it operates.
            'organization' => $virtualQueue->organization,
            'hasLogo' => $virtualQueue->organization->logo()->exists(),
            'session' => $session,
            'entry' => $entry,
            'position' => $entry?->status === QueueEntryStatus::Waiting
                ? $virtualQueue->service_strategy->dispatcher()->position($entry)
                : null,
            'waiting' => $waiting,
            'isFull' => $virtualQueue->max_waiting !== null && $waiting >= $virtualQueue->max_waiting,
            'withinHours' => $schedule->isOpenAt(now()),
            'nextOpening' => $schedule->nextOpeningAfter(now()),
        ]);
    }
}
