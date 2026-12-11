<?php

namespace App\Livewire\Queue;

use App\Enums\QueueEntryStatus;
use App\Enums\QueueSessionStatus;
use App\Models\VirtualQueue;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class SessionHistory extends Component
{
    use WithPagination;

    #[Locked]
    public int $virtualQueueId;

    #[Url]
    public string $filter = 'all';

    public function mount(VirtualQueue $virtualQueue): void
    {
        $this->authorize('update', $virtualQueue);

        $this->virtualQueueId = $virtualQueue->id;
    }

    public function updatedFilter(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $queue = VirtualQueue::query()->findOrFail($this->virtualQueueId);

        $this->authorize('update', $queue);

        $count = fn (QueueEntryStatus $status) => fn ($query) => $query->where('status', $status);

        $sessions = $queue->sessions()
            ->when($this->filter === 'active', fn ($query) => $query->where('status', '!=', QueueSessionStatus::Closed))
            ->when($this->filter === 'closed', fn ($query) => $query->where('status', QueueSessionStatus::Closed))
            ->with(['openedBy', 'closedBy'])
            ->withCount([
                'entries',
                'entries as completed_count' => $count(QueueEntryStatus::Completed),
                'entries as cancelled_count' => $count(QueueEntryStatus::Cancelled),
                'entries as no_show_count' => $count(QueueEntryStatus::NoShow),
            ])
            ->orderByDesc('id')
            ->paginate(15);

        return view('livewire.queue.session-history', ['virtualQueue' => $queue, 'sessions' => $sessions]);
    }
}
