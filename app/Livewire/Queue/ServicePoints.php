<?php

namespace App\Livewire\Queue;

use App\Actions\Access\AssignRole;
use App\Actions\Queue\ServicePointManager;
use App\Enums\AuditAction;
use App\Enums\QueueEntryStatus;
use App\Enums\Role;
use App\Livewire\Concerns\Notifies;
use App\Models\AuditLog;
use App\Models\RoleAssignment;
use App\Models\ServicePoint;
use App\Models\User;
use App\Models\VirtualQueue;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Supervisor management of a queue's service points and their workers.
 */
class ServicePoints extends Component
{
    use Notifies;

    #[Locked]
    public int $virtualQueueId;

    public string $name = '';

    public string $location = '';

    #[Locked]
    public ?int $editingId = null;

    public string $editName = '';

    public string $editLocation = '';

    /** @var array<int, string> E-mail typed into each point's "add worker" field. */
    public array $workerEmails = [];

    public function mount(VirtualQueue $virtualQueue): void
    {
        $this->authorize('update', $virtualQueue);

        $this->virtualQueueId = $virtualQueue->id;
    }

    public function add(ServicePointManager $manager): void
    {
        $queue = $this->authorizedQueue();

        $this->validate([
            'name' => ['required', 'string', 'max:80'],
            'location' => ['nullable', 'string', 'max:120'],
        ], $this->validationMessagesFor('name', 'location'));

        if ($this->attempt(fn () => $manager->create($queue, trim($this->name), trim($this->location) ?: null), 'Obslužné místo bylo přidáno.')) {
            $this->reset('name', 'location');
        }
    }

    public function edit(int $servicePointId): void
    {
        $point = $this->point($servicePointId);

        $this->editingId = $point->id;
        $this->editName = $point->name;
        $this->editLocation = $point->location ?? '';
        $this->resetErrorBag();
    }

    public function cancelEdit(): void
    {
        $this->reset('editingId', 'editName', 'editLocation');
    }

    public function save(ServicePointManager $manager): void
    {
        abort_if($this->editingId === null, 404);
        $point = $this->point($this->editingId);

        $this->validate([
            'editName' => ['required', 'string', 'max:80'],
            'editLocation' => ['nullable', 'string', 'max:120'],
        ], $this->validationMessagesFor('editName', 'editLocation'));

        if ($this->attempt(fn () => $manager->update($point, trim($this->editName), trim($this->editLocation) ?: null), 'Změny byly uloženy.')) {
            $this->cancelEdit();
        }
    }

    public function activate(int $servicePointId, ServicePointManager $manager): void
    {
        $point = $this->point($servicePointId);

        $this->attempt(fn () => $manager->setActive($point, true), 'Obslužné místo bylo aktivováno.');
    }

    public function deactivate(int $servicePointId, string $reason, ServicePointManager $manager): void
    {
        $this->destructive($servicePointId, $reason, AuditAction::ServicePointDeactivated,
            fn (ServicePoint $point) => $manager->setActive($point, false), 'Obslužné místo bylo deaktivováno.');
    }

    public function move(int $servicePointId, int $direction, ServicePointManager $manager): void
    {
        $point = $this->point($servicePointId);

        $this->attempt(fn () => $manager->move($point, $direction));
    }

    public function archive(int $servicePointId, string $reason, ServicePointManager $manager): void
    {
        $this->destructive($servicePointId, $reason, AuditAction::ServicePointArchived,
            fn (ServicePoint $point) => $manager->archive($point), 'Obslužné místo bylo archivováno.');
    }

    public function restore(int $servicePointId, ServicePointManager $manager): void
    {
        $point = $this->point($servicePointId);

        $this->attempt(fn () => $manager->restore($point), 'Obslužné místo bylo obnoveno jako neaktivní.');
    }

    public function delete(int $servicePointId, string $reason, ServicePointManager $manager): void
    {
        $this->destructive($servicePointId, $reason, AuditAction::ServicePointDeleted,
            fn (ServicePoint $point) => $manager->delete($point), 'Obslužné místo bylo odstraněno.');
    }

    private function destructive(int $servicePointId, string $reason, AuditAction $action, Closure $change, string $message): void
    {
        $point = $this->point($servicePointId);

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        $subject = "{$point->virtualQueue->name}: {$point->name}";

        if ($this->attempt(fn () => $change($point), $message)) {
            AuditLog::record(auth()->user(), $action, $subject, $reason, $point->virtualQueue->organization_id);
        }
    }

    public function addWorker(int $servicePointId, AssignRole $assignRole): void
    {
        $queue = $this->authorizedQueue();
        $point = $this->point($servicePointId);

        $this->authorize('create', [RoleAssignment::class, $queue, Role::ServicePointWorker]);

        $email = Str::lower(trim($this->workerEmails[$point->id] ?? ''));
        $user = $email === '' ? null : User::query()->memberOf($queue->organization_id)->where('email', $email)->first();

        if ($user === null) {
            $this->addError("workerEmails.{$point->id}", 'Člen organizace s tímto e-mailem neexistuje.');

            return;
        }

        if ($this->attempt(fn () => $assignRole($queue, $user, Role::ServicePointWorker, $point->id), 'Pracovník byl přidělen.')) {
            unset($this->workerEmails[$point->id]);
        }
    }

    public function removeWorker(int $roleAssignmentId, string $reason = ''): void
    {
        $assignment = $this->authorizedQueue()->roleAssignments()
            ->where('role', Role::ServicePointWorker)
            ->findOrFail($roleAssignmentId);

        $this->authorize('delete', $assignment);

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        $subject = $assignment->describe();
        $assignment->delete();
        AuditLog::record(auth()->user(), AuditAction::RoleRevoked, $subject, $reason, $assignment->virtualQueue->organization_id);

        $this->notifySuccess('Pracovník byl odebrán.');
    }

    /**
     * @return array<string, string>
     */
    private function validationMessagesFor(string $name, string $location): array
    {
        return [
            "{$name}.required" => 'Zadejte název obslužného místa.',
            "{$name}.max" => 'Název smí mít nejvýše 80 znaků.',
            "{$location}.max" => 'Umístění smí mít nejvýše 120 znaků.',
        ];
    }

    private function authorizedQueue(): VirtualQueue
    {
        $queue = VirtualQueue::query()->findOrFail($this->virtualQueueId);

        $this->authorize('update', $queue);

        return $queue;
    }

    private function point(int $servicePointId): ServicePoint
    {
        return $this->authorizedQueue()->servicePoints()->findOrFail($servicePointId);
    }

    public function render(): View
    {
        $queue = $this->authorizedQueue();

        $points = $queue->servicePoints()
            ->with([
                'roleAssignments' => fn ($query) => $query->where('role', Role::ServicePointWorker)->with('user'),
                'entries' => fn ($query) => $query->whereIn('status', QueueEntryStatus::occupying())->with('session'),
            ])
            ->withExists(['entries', 'statusChanges'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return view('livewire.queue.service-points', [
            'virtualQueue' => $queue,
            'points' => $points->whereNull('archived_at')->values(),
            'archivedPoints' => $points->whereNotNull('archived_at')->values(),
        ]);
    }
}
