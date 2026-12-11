<?php

namespace App\Livewire\Users;

use App\Actions\Access\AssignRole;
use App\Actions\Users\AccountLinks;
use App\Actions\Users\UserAdministration;
use App\Enums\AccountLinkPurpose;
use App\Enums\AccountMailStatus;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Livewire\Concerns\ConfirmsActorPassword;
use App\Livewire\Concerns\Notifies;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Models\VirtualQueue;
use App\Support\DemoGuard;
use App\Support\Tenancy\Tenancy;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One account: profile, invitation, password reset, activation, global and
 * delegated permissions, removal. Super admin only; operations that hand out
 * access additionally require the acting admin's own password. Nobody ever
 * sees or sets another person's password.
 */
class Edit extends Component
{
    use ConfirmsActorPassword, Notifies;

    #[Locked]
    public int $userId;

    /** The organization whose queues and delegated roles are managed here. */
    #[Locked]
    public ?int $contextOrganizationId = null;

    public string $name = '';

    public string $email = '';

    public ?int $queueId = null;

    public string $role = '';

    public ?int $servicePointId = null;

    /**
     * Protected, so the one-time link is rendered once and never reaches the snapshot.
     */
    protected ?string $handOverUrl = null;

    public function mount(User $user): void
    {
        $this->authorize('manage', User::class);

        $this->userId = $user->id;
        $this->contextOrganizationId = app(Tenancy::class)->current()?->id;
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

        // Whoever controls the e-mail address can take the account over.
        $previous = $user->email;
        $emailChanged = $this->email !== $previous;

        if ($emailChanged) {
            $this->confirmActorPassword();
        }

        if ($this->attempt(fn () => $users->update($user, $this->name, $this->email), 'Údaje byly uloženy.') && $emailChanged) {
            AuditLog::recordForAccount(auth()->user(), AuditAction::EmailChanged, $user, 'Úprava účtu správcem.', "{$previous} -> {$user->email}");
        }
    }

    public function resetPassword(UserAdministration $users, AccountLinks $links): void
    {
        $user = $this->target();
        abort_if($user->is(auth()->user()), 403, 'Vlastní heslo změňte v nastavení účtu.');
        $this->confirmActorPassword();

        $this->attempt(function () use ($users, $links, $user): void {
            $users->forcePasswordReset($user);
            AuditLog::recordForAccount(auth()->user(), AuditAction::PasswordResetForced, $user, 'Vynuceno správcem.');

            $delivery = $links->send($user, AccountLinkPurpose::PasswordReset, handOverIfUndelivered: true, forced: true);
            $this->handOverUrl = $delivery->url;
            $this->notifySuccess('Staré heslo přestalo platit. '.$delivery->status->label());
        });
    }

    public function resendInvitation(AccountLinks $links): void
    {
        $user = $this->target();

        if (! $this->assertMailNotFlooded($user->id)) {
            return;
        }

        $this->attempt(function () use ($links, $user): void {
            $delivery = $links->send($user, AccountLinkPurpose::Invitation);
            AuditLog::recordForAccount(auth()->user(), AuditAction::InvitationSent, $user, 'Opětovné odeslání.');

            if ($delivery->status === AccountMailStatus::Sent) {
                $this->notifySuccess($delivery->status->label());
            } else {
                $this->notifyError($delivery->status->label());
            }
        });
    }

    public function handOverInvitation(AccountLinks $links): void
    {
        $user = $this->target();
        $this->confirmActorPassword();

        $this->attempt(function () use ($links, $user): void {
            $this->handOverUrl = $links->handOver($user, AccountLinkPurpose::Invitation);
            AuditLog::recordForAccount(auth()->user(), AuditAction::InvitationLinkHandedOver, $user, 'Ruční předání odkazu.');
        });
    }

    public function revokeInvitation(string $reason, UserAdministration $users): void
    {
        $user = $this->target();

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        if ($this->attempt(fn () => $users->revokeInvitation($user), 'Pozvánka byla zneplatněna.')) {
            AuditLog::recordForAccount(auth()->user(), AuditAction::InvitationRevoked, $user, $reason);
        }
    }

    public function deactivate(string $reason, UserAdministration $users): void
    {
        $user = $this->target();

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        if ($this->attempt(fn () => $users->deactivate($user, auth()->user()), 'Účet byl deaktivován.')) {
            AuditLog::recordForAccount(auth()->user(), AuditAction::UserDeactivated, $user, $reason);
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

        // Read before the memberships disappear with the account.
        $organizationIds = $user->memberships()->pluck('organization_id');

        if ($this->attempt(fn () => $users->delete($user, auth()->user()))) {
            foreach ([null, ...$organizationIds] as $organizationId) {
                AuditLog::record(auth()->user(), AuditAction::UserDeleted, $user->email, $reason, $organizationId);
            }

            $this->redirectRoute('users.index');
        }
    }

    public function grantSuperAdmin(UserAdministration $users): void
    {
        $user = $this->target();
        $this->confirmActorPassword();

        if ($this->attempt(
            fn () => $users->setSuperAdmin($user, true, auth()->user()),
            'Oprávnění superadministrátora bylo přiděleno.',
        )) {
            AuditLog::record(auth()->user(), AuditAction::SuperAdminGranted, $user->email, 'Správa celé platformy.', null);
        }
    }

    public function revokeSuperAdmin(string $reason, UserAdministration $users): void
    {
        $user = $this->target();
        $this->confirmActorPassword();

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        if ($this->attempt(fn () => $users->setSuperAdmin($user, false, auth()->user()), 'Oprávnění superadministrátora bylo odebráno.')) {
            AuditLog::record(auth()->user(), AuditAction::SuperAdminRevoked, $user->email, $reason, null);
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

        $queue = VirtualQueue::query()->inOrganization($this->contextOrganizationId)->findOrFail($this->queueId);
        $role = Role::from($this->role);

        $this->authorize('create', [RoleAssignment::class, $queue, $role]);

        if ($this->attempt(fn () => $assignRole($queue, $user, $role, $this->servicePointId), 'Oprávnění bylo přiděleno.')) {
            $this->reset('queueId', 'servicePointId');
        }
    }

    public function revokeRole(int $roleAssignmentId, string $reason = ''): void
    {
        $assignment = $this->target()->roleAssignments()
            ->whereHas('virtualQueue', fn ($query) => $query->inOrganization($this->contextOrganizationId))
            ->findOrFail($roleAssignmentId);

        $this->authorize('delete', $assignment);

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        $subject = $assignment->describe();
        $assignment->delete();
        AuditLog::record(auth()->user(), AuditAction::RoleRevoked, $subject, $reason, $assignment->virtualQueue->organization_id);

        $this->notifySuccess('Oprávnění bylo odebráno.');
    }

    public function updatedQueueId(): void
    {
        $this->servicePointId = null;
    }

    private function target(): User
    {
        $this->authorize('manage', User::class);

        return User::query()->findOrFail($this->userId);
    }

    public function render(UserAdministration $users, DemoGuard $demo, AccountLinks $links): View
    {
        $context = $this->contextOrganizationId;

        $user = $this->target()->load([
            'memberships.organization',
            'virtualQueues' => fn ($query) => $query->inOrganization($context)->orderBy('name'),
            'roleAssignments' => fn ($query) => $query->whereHas('virtualQueue', fn ($queue) => $queue->inOrganization($context)),
            'roleAssignments.virtualQueue',
            'roleAssignments.servicePoint',
        ]);

        return view('livewire.users.edit', [
            'user' => $user,
            'isSelf' => $user->is(auth()->user()),
            'isProtected' => $demo->protects($user),
            'canGrantSuperAdmin' => $user->isActive() && ! $user->activation_pending && ! $demo->active(),
            'hasHistory' => $users->hasHistory($user),
            'context' => Organization::query()->find($context),
            'queues' => VirtualQueue::query()->inOrganization($context)->whereNull('archived_at')->orderBy('name')->get(['id', 'name']),
            'servicePoints' => $this->queueId === null ? collect() : VirtualQueue::query()->inOrganization($context)->find($this->queueId)
                ?->servicePoints()->whereNull('archived_at')->orderBy('sort_order')->get() ?? collect(),
            'handOverUrl' => $this->handOverUrl,
            'invitationExpiresAt' => $user->activation_pending ? $links->expiresAt($user, AccountLinkPurpose::Invitation) : null,
        ]);
    }
}
