<?php

namespace App\Livewire\Dashboard;

use App\Actions\Queue\CloseQueueSession;
use App\Actions\Queue\OpenQueueSession;
use App\Actions\Queue\PauseQueueSession;
use App\Actions\Queue\ResumeQueueSession;
use App\Actions\Queue\SyncQueueSchedule;
use App\Enums\AuditAction;
use App\Enums\QueueEntryStatus;
use App\Enums\QueueSessionStatus;
use App\Livewire\Concerns\Notifies;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\QueueSession;
use App\Models\VirtualQueue;
use App\Support\DemoGuard;
use App\Support\Tenancy\Tenancy;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Admin dashboard of the queues the current user has access to: search,
 * filtering, inline session lifecycle actions and queue creation. Polls so
 * counts and statuses stay live when changed elsewhere.
 */
class QueueOverviewTable extends Component
{
    use Notifies, WithPagination;

    public string $name = '';

    public string $description = '';

    #[Url]
    public string $search = '';

    #[Url]
    public string $status = 'all';

    #[Url]
    public bool $ownedOnly = false;

    /**
     * Pinned when the page loads: switching organization in another tab must
     * not redirect what this one does. Access is checked on every request.
     */
    #[Locked]
    public ?int $organizationId = null;

    public function mount(Tenancy $tenancy): void
    {
        $this->organizationId = $tenancy->current()?->id;
    }

    private function assertAccess(): void
    {
        abort_if($this->organizationId !== null && ! auth()->user()->canAccessOrganization($this->organizationId), 403);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status', 'ownedOnly'], true)) {
            $this->resetPage();
        }
    }

    public function createQueue(DemoGuard $demo): ?RedirectResponse
    {
        $organization = Organization::query()->find($this->organizationId);
        abort_if($organization === null, 403);
        $this->authorize('create', [VirtualQueue::class, $organization]);

        $data = $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
        ], [
            'name.required' => 'Zadejte název fronty.',
            'name.max' => 'Název smí mít nejvýše 120 znaků.',
            'description.max' => 'Popis smí mít nejvýše 500 znaků.',
        ]);

        if (! $this->attempt(fn () => $demo->assertQueueAllowed())) {
            return null;
        }

        $queue = VirtualQueue::create([
            'organization_id' => $organization->id,
            'user_id' => auth()->id(),
            'name' => $data['name'],
            'description' => $data['description'] ?: null,
            'timezone' => $organization->timezone,
        ]);

        return redirect()->route('queue.show', $queue);
    }

    public function openSession(int $queueId): void
    {
        $queue = VirtualQueue::query()->inOrganization($this->organizationId)->findOrFail($queueId);

        $this->authorize('update', $queue);

        $this->attempt(fn () => (new OpenQueueSession)($queue, auth()->user()), "Fronta „{$queue->name}“ byla otevřena.");
    }

    public function pauseSession(int $sessionId, string $reason = ''): void
    {
        $session = $this->managedSession($sessionId);

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        if ($this->attempt(fn () => (new PauseQueueSession)($session), "Fronta „{$session->virtualQueue->name}“ byla pozastavena.")) {
            AuditLog::record(auth()->user(), AuditAction::RunPaused, $session->virtualQueue->name, $reason, $session->virtualQueue->organization_id);
        }
    }

    public function resumeSession(int $sessionId): void
    {
        $session = $this->managedSession($sessionId);

        $this->attempt(fn () => (new ResumeQueueSession)($session), "Fronta „{$session->virtualQueue->name}“ byla obnovena.");
    }

    public function closeSession(int $sessionId, string $reason = ''): void
    {
        $session = $this->managedSession($sessionId);

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        if ($this->attempt(fn () => (new CloseQueueSession)($session, auth()->user(), $reason), "Fronta „{$session->virtualQueue->name}“ byla zavřena.")) {
            AuditLog::record(auth()->user(), AuditAction::RunClosed, $session->virtualQueue->name, $reason, $session->virtualQueue->organization_id);
        }
    }

    private function managedSession(int $sessionId): QueueSession
    {
        $session = QueueSession::query()
            ->whereHas('virtualQueue', fn ($query) => $query->inOrganization($this->organizationId))
            ->with('virtualQueue')
            ->findOrFail($sessionId);

        $this->authorize('manage', $session);

        return $session;
    }

    /**
     * @return Builder<VirtualQueue>
     */
    private function filteredQueues(): Builder
    {
        $user = auth()->user();
        $active = fn ($query) => $query->whereIn('status', [QueueSessionStatus::Open, QueueSessionStatus::Paused]);
        $search = mb_strtolower(trim($this->search));

        $administers = $this->organizationId !== null && $user->administersOrganization($this->organizationId);

        return VirtualQueue::query()
            ->inOrganization($this->organizationId)
            ->when(! $administers, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('user_id', $user->id)
                ->orWhereHas('roleAssignments', fn ($query) => $query->where('user_id', $user->id))))
            ->when($this->ownedOnly, fn (Builder $query) => $query->where('user_id', $user->id))
            // LOWER() on both sides: PostgreSQL's LIKE is case sensitive.
            ->when($search !== '', fn (Builder $query) => $query->whereRaw('LOWER(name) LIKE ?', ['%'.addcslashes($search, '%_\\').'%']))
            ->when($this->status === 'archived', fn (Builder $query) => $query->whereNotNull('archived_at'))
            ->when($this->status !== 'archived', fn (Builder $query) => $query->whereNull('archived_at'))
            ->when($this->status === 'running', fn (Builder $query) => $query->whereHas('sessions', $active))
            ->when($this->status === 'idle', fn (Builder $query) => $query->whereDoesntHave('sessions', $active));
    }

    public function render(SyncQueueSchedule $sync): View
    {
        $this->assertAccess();

        $this->filteredQueues()->where('auto_session', true)->with('openingHours')->get()->each(fn (VirtualQueue $queue) => $sync($queue));

        $queues = $this->filteredQueues()
            ->withCount(['servicePoints as active_service_points_count' => fn ($query) => $query->where('is_active', true)])
            ->with(['activeSession' => fn ($query) => $query->withCount([
                'entries as waiting_count' => fn ($query) => $query->where('status', QueueEntryStatus::Waiting),
                'entries as busy_count' => fn ($query) => $query->whereIn('status', QueueEntryStatus::occupying()),
            ])])
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(15);

        return view('livewire.dashboard.queue-overview-table', [
            'queues' => $queues,
            'organization' => Organization::query()->find($this->organizationId),
        ]);
    }
}
