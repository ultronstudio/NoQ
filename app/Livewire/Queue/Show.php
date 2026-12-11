<?php

namespace App\Livewire\Queue;

use App\Actions\Queue\CallNextEntry;
use App\Actions\Queue\CancelEntry;
use App\Actions\Queue\CloseQueueSession;
use App\Actions\Queue\CompleteEntry;
use App\Actions\Queue\ExpireCalledEntries;
use App\Actions\Queue\MarkEntryNoShow;
use App\Actions\Queue\OpenQueueSession;
use App\Actions\Queue\PauseQueueSession;
use App\Actions\Queue\ResumeQueueSession;
use App\Actions\Queue\StartServingEntry;
use App\Actions\Queue\SyncQueueSchedule;
use App\Enums\AuditAction;
use App\Enums\QueueEntryStatus;
use App\Enums\StatusChangeActor;
use App\Livewire\Concerns\Notifies;
use App\Models\AuditLog;
use App\Models\QueueEntry;
use App\Models\QueueSession;
use App\Models\ServicePoint;
use App\Models\VirtualQueue;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Operator console for a single VirtualQueue: session lifecycle, calling
 * and resolving entries, and live counters.
 * Polls on an interval so the view stays current when multiple operators
 * work the same queue concurrently.
 */
class Show extends Component
{
    use Notifies;

    #[Locked]
    public int $virtualQueueId;

    public function mount(VirtualQueue $virtualQueue): void
    {
        $this->authorize('view', $virtualQueue);

        $this->virtualQueueId = $virtualQueue->id;
    }

    public function openSession(): void
    {
        $queue = $this->virtualQueue();

        $this->authorize('update', $queue);

        $this->attempt(fn () => (new OpenQueueSession)($queue, auth()->user()), 'Fronta byla otevřena.');
    }

    public function pauseSession(string $reason = ''): void
    {
        if (($session = $this->activeSession()) === null) {
            return;
        }

        $this->authorize('manage', $session);

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        if ($this->attempt(fn () => (new PauseQueueSession)($session), 'Fronta byla pozastavena.')) {
            AuditLog::record(auth()->user(), AuditAction::RunPaused, $session->virtualQueue->name, $reason, $session->virtualQueue->organization_id);
        }
    }

    public function resumeSession(): void
    {
        if (($session = $this->activeSession()) === null) {
            return;
        }

        $this->authorize('manage', $session);

        $this->attempt(fn () => (new ResumeQueueSession)($session), 'Fronta byla obnovena.');
    }

    public function closeSession(string $reason = ''): void
    {
        if (($session = $this->activeSession()) === null) {
            return;
        }

        $this->authorize('manage', $session);

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        if ($this->attempt(fn () => (new CloseQueueSession)($session, auth()->user(), $reason), 'Fronta byla zavřena.')) {
            AuditLog::record(auth()->user(), AuditAction::RunClosed, $session->virtualQueue->name, $reason, $session->virtualQueue->organization_id);
        }
    }

    /**
     * Calls the next entry without the caller picking a counter: the longest
     * idle free point among those the caller may operate receives it.
     */
    public function callNext(): void
    {
        $this->call(null);
    }

    /**
     * Calls a specific entry; only meaningful for the manual strategy.
     */
    public function callEntry(int $entryId): void
    {
        $this->call($entryId);
    }

    private function call(?int $entryId): void
    {
        $virtualQueue = $this->virtualQueue();

        $this->authorize('view', $virtualQueue);

        if (($session = $this->activeSession()) === null) {
            return;
        }

        if ($entryId === null && $virtualQueue->service_strategy->dispatcher()->requiresSelection()) {
            $this->notifyError('V této frontě vyberte konkrétní lístek.');

            return;
        }

        $operableIds = auth()->user()->operableServicePointIdsFor($virtualQueue);

        if ($operableIds === []) {
            $this->notifyError('Nemáte přiřazenou žádnou obslužnou přepážku.');

            return;
        }

        $this->attempt(function () use ($session, $operableIds, $entryId): void {
            $entry = (new CallNextEntry)(
                $session,
                auth()->user(),
                entryId: $entryId,
                candidates: ServicePoint::query()->whereKey($operableIds)->get()->toBase(),
            );

            $this->notifySuccess("Zavoláno pořadové číslo {$entry->label()} na „{$entry->servicePoint?->name}“.");
        });
    }

    /**
     * The called visitor has arrived.
     */
    public function startServing(int $entryId): void
    {
        $entry = $this->manageableEntry($entryId);

        $this->attempt(fn () => (new StartServingEntry)($entry, auth()->user()), "Lístek {$entry->label()} je v obsluze.");
    }

    public function completeEntry(int $entryId): void
    {
        $entry = $this->manageableEntry($entryId);

        $this->attempt(fn () => (new CompleteEntry)($entry, auth()->user()), "Lístek {$entry->label()} byl dokončen.");
    }

    public function cancelEntry(int $entryId, string $reason = ''): void
    {
        $entry = $this->manageableEntry($entryId);

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        $this->attempt(
            fn () => (new CancelEntry)($entry, StatusChangeActor::Operator, auth()->user(), $reason),
            "Lístek {$entry->label()} byl zrušen.",
        );
    }

    public function noShowEntry(int $entryId, string $reason = ''): void
    {
        $entry = $this->manageableEntry($entryId);

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        $this->attempt(
            fn () => (new MarkEntryNoShow)($entry, auth()->user(), $reason),
            "Lístek {$entry->label()} byl označen jako nedostavený.",
        );
    }

    /**
     * An entry of this queue only, which the current user may act on.
     */
    private function manageableEntry(int $entryId): QueueEntry
    {
        $entry = QueueEntry::query()
            ->whereKey($entryId)
            ->whereHas('session', fn ($query) => $query->where('virtual_queue_id', $this->virtualQueueId))
            ->firstOrFail();

        $this->authorize('manage', $entry);

        // So that an action on an overdue call sees it as already expired.
        (new ExpireCalledEntries)($entry->session);

        return $entry;
    }

    private function virtualQueue(): VirtualQueue
    {
        return VirtualQueue::query()->with('openingHours')->findOrFail($this->virtualQueueId);
    }

    /**
     * The running session, or null after telling the user there is none (the
     * page may be stale, or the call crafted by hand).
     */
    private function activeSession(): ?QueueSession
    {
        $session = $this->virtualQueue()->activeSession()->first();

        if ($session === null) {
            $this->notifyError('Fronta nemá aktivní provozní běh.');
        }

        return $session;
    }

    public function render(SyncQueueSchedule $sync): View
    {
        $virtualQueue = $this->virtualQueue();

        // Re-checked on every poll: access may have been revoked meanwhile.
        $this->authorize('view', $virtualQueue);
        $sync($virtualQueue);

        $session = $virtualQueue->activeSession()->with('openedBy')->first();

        $currentEntries = collect();
        $waitingEntries = collect();
        $stats = array_fill_keys(array_column(QueueEntryStatus::cases(), 'value'), 0) + ['issued' => 0];

        if ($session !== null) {
            $currentEntries = $session->entries()
                ->whereIn('status', QueueEntryStatus::occupying())
                ->with(['servicePoint', 'session', 'call'])
                ->orderBy('number')
                ->get();

            $waitingEntries = $session->entries()
                ->where('status', QueueEntryStatus::Waiting)
                ->with('session')
                ->orderBy('number')
                ->limit(50)
                ->get();

            $counts = $session->entries()->toBase()
                ->selectRaw('status, COUNT(*) AS total')
                ->groupBy('status')
                ->pluck('total', 'status');

            foreach (QueueEntryStatus::cases() as $status) {
                $stats[$status->value] = (int) ($counts[$status->value] ?? 0);
            }

            $stats['issued'] = (int) $counts->sum();
        }

        $operableIds = auth()->user()->operableServicePointIdsFor($virtualQueue);
        $availablePoints = ServicePoint::query()->available()->where('virtual_queue_id', $virtualQueue->id);

        return view('livewire.queue.show', [
            'virtualQueue' => $virtualQueue,
            'session' => $session,
            'currentEntries' => $currentEntries,
            'waitingEntries' => $waitingEntries,
            'stats' => $stats,
            'canCallNext' => $operableIds !== [],
            'hasAvailableServicePoint' => (clone $availablePoints)->exists(),
            'hasFreeServicePoint' => (clone $availablePoints)
                ->whereKey($operableIds)
                ->whereNotIn('service_points.id', $currentEntries->pluck('service_point_id')->filter()->all())
                ->exists(),
            'manualSelection' => $virtualQueue->service_strategy->dispatcher()->requiresSelection(),
            'withinHours' => $virtualQueue->schedule()->isOpenAt(now()),
        ]);
    }
}
