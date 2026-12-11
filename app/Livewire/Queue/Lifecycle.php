<?php

namespace App\Livewire\Queue;

use App\Actions\Queue\ArchiveQueue;
use App\Actions\Queue\DeleteQueue;
use App\Enums\AuditAction;
use App\Enums\QueueEntryStatus;
use App\Enums\Role;
use App\Livewire\Concerns\Notifies;
use App\Models\AuditLog;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Models\VirtualQueue;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Ownership, archiving and deletion of a queue: owner or super admin only.
 */
class Lifecycle extends Component
{
    use Notifies;

    #[Locked]
    public int $virtualQueueId;

    public string $ownerEmail = '';

    public function mount(VirtualQueue $virtualQueue): void
    {
        $this->authorize('delete', $virtualQueue);

        $this->virtualQueueId = $virtualQueue->id;
    }

    public function archive(bool $closeActiveSession, string $reason, ArchiveQueue $archive): void
    {
        $queue = $this->authorizedQueue();

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        if ($this->attempt(fn () => $archive($queue, auth()->user(), $closeActiveSession, $reason))) {
            AuditLog::record(auth()->user(), AuditAction::QueueArchived, $queue->name, $reason, $queue->organization_id);
            $this->redirectRoute('queue.settings', $queue);
        }
    }

    public function restore(): void
    {
        $queue = $this->authorizedQueue();

        DB::transaction(function () use ($queue): void {
            // Whoever took another counter while this queue was archived stays there.
            $elsewhere = RoleAssignment::query()->atServicePoint()
                ->whereHas('virtualQueue', fn ($query) => $query->where('organization_id', $queue->organization_id))
                ->pluck('user_id');
            $queue->roleAssignments()->where('role', Role::ServicePointWorker)->whereIn('user_id', $elsewhere)->delete();
            $queue->forceFill(['archived_at' => null])->save();
        });

        $this->redirectRoute('queue.settings', $queue);
    }

    public function destroy(string $reason, DeleteQueue $delete): void
    {
        $queue = $this->authorizedQueue();

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        if ($this->attempt(fn () => $delete($queue))) {
            AuditLog::record(auth()->user(), AuditAction::QueueDeleted, $queue->name, $reason, $queue->organization_id);
            $this->redirectRoute('dashboard');
        }
    }

    public function transferOwnership(string $reason = ''): void
    {
        $queue = $this->authorizedQueue();

        $this->validate(
            ['ownerEmail' => ['required', 'email']],
            ['ownerEmail.required' => 'Zadejte e-mail nového vlastníka.', 'ownerEmail.email' => 'Zadejte platný e-mail.'],
        );

        $owner = User::query()->memberOf($queue->organization_id)->where('email', Str::lower($this->ownerEmail))->whereNull('deactivated_at')->first();

        if ($owner === null) {
            $this->addError('ownerEmail', 'Aktivní člen organizace s tímto e-mailem neexistuje.');

            return;
        }

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        $queue->update(['user_id' => $owner->id]);
        AuditLog::record(auth()->user(), AuditAction::OwnershipTransferred, "{$queue->name} -> {$owner->email}", $reason, $queue->organization_id);

        if (auth()->user()->can('update', $queue)) {
            $this->redirectRoute('queue.settings', $queue);
        } else {
            $this->redirectRoute('dashboard');
        }
    }

    private function authorizedQueue(): VirtualQueue
    {
        $queue = VirtualQueue::query()->findOrFail($this->virtualQueueId);

        $this->authorize('delete', $queue);

        return $queue;
    }

    public function render(): View
    {
        $queue = $this->authorizedQueue()->load('user');

        return view('livewire.queue.lifecycle', [
            'virtualQueue' => $queue,
            'hasActiveSession' => $queue->activeSession()->exists(),
            'isServing' => $queue->activeSession()
                ->whereHas('entries', fn ($query) => $query->whereIn('status', QueueEntryStatus::occupying()))
                ->exists(),
            'hasHistory' => $queue->sessions()->exists(),
        ]);
    }
}
