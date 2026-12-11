<?php

namespace App\Livewire\Organization;

use App\Actions\Access\AssignRole;
use App\Actions\Organizations\Memberships;
use App\Actions\Users\AccountLinkDelivery;
use App\Actions\Users\AccountLinks;
use App\Enums\AccountLinkPurpose;
use App\Enums\AccountMailStatus;
use App\Enums\AuditAction;
use App\Enums\OrganizationRole;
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
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One member as their organization sees them: role, queue access, invitation
 * and membership. The account itself (name, e-mail, deactivation) belongs to
 * the platform, and nothing about other organizations is shown.
 */
class Member extends Component
{
    use ConfirmsActorPassword, Notifies;

    #[Locked]
    public ?int $organizationId = null;

    #[Locked]
    public int $userId;

    public string $organizationRole = '';

    public ?int $queueId = null;

    public string $queueRole = '';

    public ?int $servicePointId = null;

    /** Protected, so the one-time link never reaches the snapshot. */
    protected ?string $handOverUrl = null;

    public function mount(User $user, Tenancy $tenancy): void
    {
        $this->organizationId = $tenancy->current()?->id;
        $this->userId = $user->id;
        $this->queueRole = Role::ServicePointWorker->value;
        $this->organizationRole = $this->membershipRole()->value;
    }

    public function saveRole(Memberships $memberships): void
    {
        $this->validate(['organizationRole' => ['required', Rule::enum(OrganizationRole::class)]]);

        $this->attempt(
            fn () => $memberships->changeRole($this->organization(), $this->target(), OrganizationRole::from($this->organizationRole), auth()->user()),
            'Role byla uložena.',
        );
        $this->organizationRole = $this->membershipRole()->value;
    }

    public function resendInvitation(Memberships $memberships): void
    {
        $user = $this->target();

        if (! $this->assertMailNotFlooded($user->id)) {
            return;
        }

        $this->attempt(fn () => $this->report($memberships->sendInvitation($this->organization(), $user, auth()->user())));
    }

    public function handOverInvitation(Memberships $memberships): void
    {
        $user = $this->target();
        $this->confirmActorPassword();

        $this->attempt(function () use ($memberships, $user): void {
            $this->handOverUrl = $memberships->handOverInvitation($this->organization(), $user, auth()->user());
        });
    }

    public function revokeInvitation(string $reason, Memberships $memberships): void
    {
        $user = $this->target();

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        $this->attempt(fn () => $memberships->revokeInvitation($this->organization(), $user, auth()->user(), $reason), 'Pozvánka byla zneplatněna.');
    }

    public function sendPasswordReset(Memberships $memberships): void
    {
        $user = $this->target();

        if (! $this->assertMailNotFlooded($user->id)) {
            return;
        }

        $this->attempt(fn () => $this->report($memberships->sendPasswordReset($this->organization(), $user)));
    }

    public function forcePasswordReset(Memberships $memberships): void
    {
        $user = $this->target();
        $this->confirmActorPassword();

        $this->attempt(function () use ($memberships, $user): void {
            $delivery = $memberships->forcePasswordReset($this->organization(), $user, auth()->user());
            $this->handOverUrl = $delivery->url;
            $this->notifySuccess('Staré heslo přestalo platit. '.$delivery->status->label());
        });
    }

    public function assignRole(AssignRole $assignRole): void
    {
        $organization = $this->organization();
        $user = $this->target();

        $this->validate([
            'queueId' => ['required', 'integer'],
            'queueRole' => ['required', Rule::enum(Role::class)],
            'servicePointId' => ['nullable', 'integer'],
        ], ['queueId.required' => 'Vyberte frontu.']);

        $queue = VirtualQueue::query()->inOrganization($organization->id)->findOrFail($this->queueId);
        $role = Role::from($this->queueRole);

        $this->authorize('create', [RoleAssignment::class, $queue, $role]);

        if ($this->attempt(fn () => $assignRole($queue, $user, $role, $this->servicePointId), 'Oprávnění bylo přiděleno.')) {
            $this->reset('queueId', 'servicePointId');
        }
    }

    public function revokeRole(int $roleAssignmentId, string $reason = ''): void
    {
        $organization = $this->organization();
        $assignment = $this->target()->roleAssignments()
            ->whereHas('virtualQueue', fn ($query) => $query->inOrganization($organization->id))
            ->findOrFail($roleAssignmentId);

        $this->authorize('delete', $assignment);

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        $subject = $assignment->describe();
        $assignment->delete();
        AuditLog::record(auth()->user(), AuditAction::RoleRevoked, $subject, $reason, $organization->id);

        $this->notifySuccess('Oprávnění bylo odebráno.');
    }

    public function removeMember(string $reason, Memberships $memberships): void
    {
        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        if ($this->attempt(fn () => $memberships->remove($this->organization(), $this->target(), auth()->user(), $reason))) {
            $this->redirectRoute('organization.members');
        }
    }

    public function updatedQueueId(): void
    {
        $this->servicePointId = null;
    }

    private function report(AccountLinkDelivery $delivery): void
    {
        $this->handOverUrl = $delivery->url;

        if ($delivery->status === AccountMailStatus::Sent) {
            $this->notifySuccess($delivery->status->label());
        } else {
            $this->notifyError($delivery->status->label());
        }
    }

    private function organization(): Organization
    {
        $organization = Organization::query()->find($this->organizationId);
        abort_if($organization === null, 403);
        $this->authorize('manage', $organization);

        return $organization;
    }

    /**
     * Only members of this organization: anybody else does not exist here.
     */
    private function target(): User
    {
        return User::query()->memberOf($this->organization()->id)->findOrFail($this->userId);
    }

    private function membershipRole(): OrganizationRole
    {
        return $this->target()->memberships()->where('organization_id', $this->organizationId)->firstOrFail()->role;
    }

    public function render(Memberships $memberships, AccountLinks $links, DemoGuard $demo): View
    {
        $organization = $this->organization();
        $user = $this->target()->load([
            'virtualQueues' => fn ($query) => $query->inOrganization($organization->id)->orderBy('name'),
            'roleAssignments' => fn ($query) => $query->whereHas('virtualQueue', fn ($queue) => $queue->inOrganization($organization->id)),
            'roleAssignments.virtualQueue',
            'roleAssignments.servicePoint',
        ]);

        return view('livewire.organization.member', [
            'user' => $user,
            'isSelf' => $user->is(auth()->user()),
            'isProtected' => $demo->protects($user),
            'controls' => $memberships->mayControl($organization, $user, auth()->user()),
            'invitationExpiresAt' => $user->activation_pending ? $links->expiresAt($user, AccountLinkPurpose::Invitation) : null,
            'timezone' => $organization->timezone,
            'handOverUrl' => $this->handOverUrl,
            'queues' => VirtualQueue::query()->inOrganization($organization->id)->whereNull('archived_at')->orderBy('name')->get(['id', 'name']),
            'servicePoints' => $this->queueId === null ? collect() : VirtualQueue::query()->inOrganization($organization->id)->find($this->queueId)
                ?->servicePoints()->whereNull('archived_at')->orderBy('sort_order')->get() ?? collect(),
        ]);
    }
}
