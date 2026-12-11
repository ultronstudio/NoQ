<?php

namespace App\Livewire\Users;

use App\Actions\Access\AssignRole;
use App\Actions\Users\UserAdministration;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Livewire\Concerns\Notifies;
use App\Models\AuditLog;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Models\VirtualQueue;
use App\Support\DemoGuard;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One account: profile, password reset, activation, global and delegated
 * permissions, removal. Super admin only; operations that hand out access
 * additionally require the acting admin's own password.
 */
class Edit extends Component
{
    use Notifies;

    #[Locked]
    public int $userId;

    public string $name = '';

    public string $email = '';

    public string $currentPassword = '';

    public ?int $queueId = null;

    public string $role = '';

    public ?int $servicePointId = null;

    protected ?string $temporaryPassword = null;

    public function mount(User $user): void
    {
        $this->authorize('manage', User::class);

        $this->userId = $user->id;
        $this->name = $user->name;
        $this->email = $user->email;
        $this->role = Role::ServicePointWorker->value;
    }

    public function saveProfile(UserAdministration $users): void
    {
        $user = $this->target();
        $this->email = Str::lower(trim($this->email));

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
        ], [
            'name.required' => 'Zadejte jméno.',
            'email.required' => 'Zadejte e-mail.',
            'email.email' => 'Zadejte platný e-mail.',
            'email.unique' => 'Účet s tímto e-mailem už existuje.',
        ]);

        $this->attempt(fn () => $users->update($user, $this->name, $this->email), 'Údaje byly uloženy.');
    }

    public function resetPassword(UserAdministration $users): void
    {
        $user = $this->target();
        abort_if($user->is(auth()->user()), 403, 'Vlastní heslo změňte v nastavení účtu.');
        $this->confirmActorPassword();

        $this->attempt(function () use ($users, $user): void {
            $this->temporaryPassword = $users->resetPassword($user);
        });
    }

    public function deactivate(string $reason, UserAdministration $users): void
    {
        $user = $this->target();

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        if ($this->attempt(fn () => $users->deactivate($user, auth()->user()), 'Účet byl deaktivován.')) {
            AuditLog::record(auth()->user(), AuditAction::UserDeactivated, $user->email, $reason);
        }
    }

    public function activate(UserAdministration $users): void
    {
        $user = $this->target();

        $this->attempt(fn () => $users->activate($user), 'Účet byl aktivován.');
    }

    public function delete(string $reason, UserAdministration $users): void
    {
        $user = $this->target();

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        if ($this->attempt(fn () => $users->delete($user, auth()->user()))) {
            AuditLog::record(auth()->user(), AuditAction::UserDeleted, $user->email, $reason);
            $this->redirectRoute('users.index');
        }
    }

    public function grantSuperAdmin(UserAdministration $users): void
    {
        $user = $this->target();
        $this->confirmActorPassword();

        $this->attempt(
            fn () => $users->setSuperAdmin($user, true, auth()->user()),
            'Oprávnění superadministrátora bylo přiděleno.',
        );
    }

    public function revokeSuperAdmin(string $reason, UserAdministration $users): void
    {
        $user = $this->target();
        $this->confirmActorPassword();

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        if ($this->attempt(fn () => $users->setSuperAdmin($user, false, auth()->user()), 'Oprávnění superadministrátora bylo odebráno.')) {
            AuditLog::record(auth()->user(), AuditAction::SuperAdminRevoked, $user->email, $reason);
        }
    }

    public function assignRole(AssignRole $assignRole): void
    {
        $user = $this->target();

        $this->validate([
            'queueId' => ['required', 'integer'],
            'role' => ['required', Rule::enum(Role::class)],
            'servicePointId' => ['nullable', 'integer'],
        ], ['queueId.required' => 'Vyberte frontu.']);

        $queue = VirtualQueue::query()->findOrFail($this->queueId);
        $role = Role::from($this->role);

        $this->authorize('create', [RoleAssignment::class, $queue, $role]);

        if ($this->attempt(fn () => $assignRole($queue, $user, $role, $this->servicePointId), 'Oprávnění bylo přiděleno.')) {
            $this->reset('queueId', 'servicePointId');
        }
    }

    public function revokeRole(int $roleAssignmentId, string $reason = ''): void
    {
        $assignment = $this->target()->roleAssignments()->findOrFail($roleAssignmentId);

        $this->authorize('delete', $assignment);

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        $subject = $assignment->describe();
        $assignment->delete();
        AuditLog::record(auth()->user(), AuditAction::RoleRevoked, $subject, $reason);

        $this->notifySuccess('Oprávnění bylo odebráno.');
    }

    public function updatedQueueId(): void
    {
        $this->servicePointId = null;
    }

    private function confirmActorPassword(): void
    {
        $key = 'noq:confirm-password:'.auth()->id();
        $password = $this->currentPassword;
        $this->reset('currentPassword');

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['currentPassword' => 'Příliš mnoho pokusů. Zkuste to za minutu.']);
        }

        if (! Hash::check($password, auth()->user()->password)) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages(['currentPassword' => 'Zadejte správné heslo svého účtu.']);
        }

        RateLimiter::clear($key);
    }

    private function target(): User
    {
        $this->authorize('manage', User::class);

        return User::query()->findOrFail($this->userId);
    }

    public function render(UserAdministration $users, DemoGuard $demo): View
    {
        $user = $this->target()->load([
            'virtualQueues' => fn ($query) => $query->orderBy('name'),
            'roleAssignments.virtualQueue',
            'roleAssignments.servicePoint',
        ]);

        return view('livewire.users.edit', [
            'user' => $user,
            'isSelf' => $user->is(auth()->user()),
            'isProtected' => $demo->protects($user),
            'canGrantSuperAdmin' => $user->isActive() && ! $demo->active(),
            'hasHistory' => $users->hasHistory($user),
            'queues' => VirtualQueue::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name']),
            'servicePoints' => $this->queueId === null ? collect() : VirtualQueue::query()->find($this->queueId)
                ?->servicePoints()->whereNull('archived_at')->orderBy('sort_order')->get() ?? collect(),
            'temporaryPassword' => $this->temporaryPassword,
        ]);
    }
}
