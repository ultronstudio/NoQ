<?php

namespace App\Livewire\Queue;

use App\Enums\QueueEntryStatus;
use App\Models\QueueSession;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Read-only list of one run's tickets with their status history.
 */
class SessionEntries extends Component
{
    use WithPagination;

    #[Locked]
    public int $sessionId;

    #[Url]
    public string $status = '';

    #[Url]
    public string $number = '';

    public function mount(QueueSession $session): void
    {
        $this->authorize('update', $session->virtualQueue);

        $this->sessionId = $session->id;
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $session = QueueSession::query()->with('virtualQueue')->findOrFail($this->sessionId);

        $this->authorize('update', $session->virtualQueue);

        $status = QueueEntryStatus::tryFrom($this->status);

        $entries = $session->entries()
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->when(ctype_digit($this->number), fn ($query) => $query->where('number', (int) $this->number))
            ->with(['session', 'servicePoint', 'statusChanges' => fn ($query) => $query->orderBy('id'), 'statusChanges.changedBy'])
            ->orderBy('number')
            ->paginate(25);

        return view('livewire.queue.session-entries', [
            'virtualQueue' => $session->virtualQueue,
            'entries' => $entries,
        ]);
    }
}
