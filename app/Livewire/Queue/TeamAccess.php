<?php

namespace App\Livewire\Queue;

use App\Actions\Access\AssignRole;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Exceptions\Queue\QueueDomainException;
use App\Livewire\Concerns\Notifies;
use App\Models\AuditLog;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Models\VirtualQueue;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Lets a queue supervisor (or super admin) see and manage who has
 * delegated access to a VirtualQueue. ServicePointWorker assignments are
 * open to any supervisor; QueueSupervisor assignments are super-admin
 * only (see App\Policies\RoleAssignmentPolicy).
 */
class TeamAccess extends Component
{
    use Notifies;

    #[Locked]
    public int $virtualQueueId;

    public string $email = '';

    public string $role = '';

    public ?int $servicePointId = null;

    public function mount(VirtualQueue $virtualQueue): void
    {
        $this->authorize('update', $virtualQueue);

        $this->virtualQueueId = $virtualQueue->id;
        $this->role = Role::ServicePointWorker->value;
    }

    public function assign(AssignRole $assignRole): void
    {
        $virtualQueue = $this->authorizedQueue();

        $data = $this->validate([
            'email' => ['required', 'email'],
            'role' => ['required', Rule::enum(Role::class)],
            'servicePointId' => ['nullable', 'integer'],
        ], [
            'email.required' => 'Zadejte e-mail uživatele.',
            'email.email' => 'Zadejte platný e-mail.',
            'role.required' => 'Vyberte roli.',
        ]);

        $role = Role::from($data['role']);

        $this->authorize('create', [RoleAssignment::class, $virtualQueue, $role]);

        $user = User::query()->memberOf($virtualQueue->organization_id)->where('email', Str::lower($data['email']))->first();

        if ($user === null) {
            $this->addError('email', 'Člen organizace s tímto e-mailem neexistuje.');

            return;
        }

        try {
            $assignRole($virtualQueue, $user, $role, $this->servicePointId);
        } catch (QueueDomainException $e) {
            $this->addError($role === Role::ServicePointWorker && $this->servicePointId === null ? 'servicePointId' : 'email', $e->userMessage());

            return;
        }

        $this->reset(['email', 'servicePointId']);

        $this->notifySuccess("Role byla přiřazena uživateli {$user->name}.");
    }

    public function revoke(int $roleAssignmentId, string $reason = ''): void
    {
        $assignment = $this->authorizedQueue()->roleAssignments()->findOrFail($roleAssignmentId);

        $this->authorize('delete', $assignment);

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        $subject = $assignment->describe();
        $assignment->delete();
        AuditLog::record(auth()->user(), AuditAction::RoleRevoked, $subject, $reason, $assignment->virtualQueue->organization_id);

        $this->notifySuccess('Přístup byl odebrán.');
    }

    private function authorizedQueue(): VirtualQueue
    {
        $queue = VirtualQueue::query()->findOrFail($this->virtualQueueId);

        $this->authorize('update', $queue);

        return $queue;
    }

    public function render(): View
    {
        $virtualQueue = $this->authorizedQueue();

        $assignments = $virtualQueue->roleAssignments()
            ->with(['user', 'servicePoint'])
            ->orderBy('role')
            ->get();

        return view('livewire.queue.team-access', [
            'assignments' => $assignments,
            'servicePoints' => $virtualQueue->servicePoints()->whereNull('archived_at')->orderBy('sort_order')->orderBy('name')->get(),
            'canAssignSupervisor' => auth()->user()->administersOrganization($virtualQueue->organization_id),
            'archived' => $virtualQueue->isArchived(),
        ]);
    }
}
