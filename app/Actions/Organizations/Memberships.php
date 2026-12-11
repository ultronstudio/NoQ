<?php

namespace App\Actions\Organizations;

use App\Actions\Users\AccountLinkDelivery;
use App\Actions\Users\AccountLinks;
use App\Actions\Users\UserAdministration;
use App\Enums\AccountLinkPurpose;
use App\Enums\AuditAction;
use App\Enums\OrganizationRole;
use App\Exceptions\UserAdministrationException;
use App\Models\AuditLog;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Models\VirtualQueue;
use App\Support\DemoGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Who belongs to an organization. Authorization (who may call this) is
 * OrganizationPolicy's job; the invariants live here.
 *
 * An account is global and may belong to several organizations, so an
 * organization admin never gets power over the account itself unless it
 * belongs to their organization alone. Otherwise showing a link or forcing a
 * password reset would let one organization take over a person who also works
 * in another. Platform administrators are not restricted this way.
 */
final class Memberships
{
    public function __construct(
        private readonly UserAdministration $users,
        private readonly AccountLinks $links,
        private readonly DemoGuard $demo,
    ) {}

    /**
     * Adds a person by e-mail, inviting them when they have no account yet.
     * An existing account is reused, never duplicated.
     *
     * @return array{0: User, 1: AccountLinkDelivery|null} The delivery is null when no invitation was needed.
     */
    public function add(Organization $organization, string $name, string $email, OrganizationRole $role, User $actor): array
    {
        $email = Str::lower(trim($email));

        $user = DB::transaction(function () use ($organization, $name, $email, $role, $actor): User {
            Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $user = User::query()->where('email', $email)->lockForUpdate()->first();

            if ($user === null) {
                $user = $this->users->invite($name, $email);
            } else {
                $this->assertMayJoin($organization, $user, $actor);

                // A link somebody has seen must not become a way into one more organization.
                if ($user->account_link_handed_over) {
                    $this->links->revoke($user);
                    $user->forceFill(['account_link_handed_over' => false])->save();
                }
            }

            Membership::create(['organization_id' => $organization->id, 'user_id' => $user->id, 'role' => $role]);
            AuditLog::record($actor, AuditAction::MemberAdded, $user->email, $role->label(), $organization->id);

            return $user;
        }, 3);

        if (! $user->activation_pending || ! $user->isActive()) {
            return [$user, null];
        }

        return [$user, $this->sendInvitation($organization, $user, $actor)];
    }

    /**
     * (Re)sends the invitation by e-mail. The link is returned only when the
     * e-mail failed and the actor is entitled to hold it.
     */
    public function sendInvitation(Organization $organization, User $user, User $actor): AccountLinkDelivery
    {
        $this->membership($organization, $user);

        $delivery = $this->links->send(
            $user,
            AccountLinkPurpose::Invitation,
            handOverIfUndelivered: fn (User $locked): bool => $this->mayControl($organization, $locked, $actor),
            organizationName: $organization->name,
        );

        AuditLog::record($actor, AuditAction::InvitationSent, $user->email, 'Odeslání pozvánky.', $organization->id);

        return $delivery;
    }

    public function handOverInvitation(Organization $organization, User $user, User $actor): string
    {
        return $this->controlled($organization, $user, $actor, function () use ($organization, $user, $actor): string {
            $url = $this->links->handOver($user, AccountLinkPurpose::Invitation);
            AuditLog::record($actor, AuditAction::InvitationLinkHandedOver, $user->email, 'Ruční předání odkazu.', $organization->id);

            return $url;
        });
    }

    public function revokeInvitation(Organization $organization, User $user, User $actor, string $reason): void
    {
        $this->controlled($organization, $user, $actor, function () use ($organization, $user, $actor, $reason): void {
            $this->users->revokeInvitation($user);
            AuditLog::record($actor, AuditAction::InvitationRevoked, $user->email, $reason, $organization->id);
        });
    }

    /**
     * Sends the ordinary reset e-mail: the same thing the person can do alone.
     */
    public function sendPasswordReset(Organization $organization, User $user): AccountLinkDelivery
    {
        $this->membership($organization, $user);

        return $this->links->send($user, AccountLinkPurpose::PasswordReset, organizationName: $organization->name);
    }

    public function forcePasswordReset(Organization $organization, User $user, User $actor): AccountLinkDelivery
    {
        if ($user->is($actor)) {
            throw new UserAdministrationException('Vlastní heslo změňte v nastavení účtu.');
        }

        $this->controlled($organization, $user, $actor, function () use ($organization, $user, $actor): void {
            $this->users->forcePasswordReset($user);
            AuditLog::record($actor, AuditAction::PasswordResetForced, $user->email, 'Vynuceno správcem.', $organization->id);
        });

        return $this->links->send(
            $user,
            AccountLinkPurpose::PasswordReset,
            handOverIfUndelivered: fn (User $locked): bool => $this->mayControl($organization, $locked, $actor),
            forced: true,
            organizationName: $organization->name,
        );
    }

    public function changeRole(Organization $organization, User $user, OrganizationRole $role, User $actor): void
    {
        $this->demo->assertAccountChangeable($user);

        DB::transaction(function () use ($organization, $user, $role, $actor): void {
            Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $membership = $this->membership($organization, $user);

            if ($membership->role === $role) {
                return;
            }

            if ($user->is($actor)) {
                throw new UserAdministrationException('Vlastní roli změnit nelze.');
            }

            if ($membership->role === OrganizationRole::Admin) {
                $this->assertAnotherAdmin($organization, $user);
            }

            $membership->update(['role' => $role]);
            AuditLog::record($actor, AuditAction::MemberRoleChanged, $user->email, $role->label(), $organization->id);
        }, 3);
    }

    /**
     * Removes the person from this organization only. The account, its other
     * memberships and its history stay.
     */
    public function remove(Organization $organization, User $user, User $actor, string $reason): void
    {
        $this->demo->assertAccountChangeable($user);

        if ($user->is($actor)) {
            throw new UserAdministrationException('Sami sebe z organizace odebrat nemůžete.');
        }

        DB::transaction(function () use ($organization, $user, $actor, $reason): void {
            Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $membership = $this->membership($organization, $user);

            if ($membership->role === OrganizationRole::Admin) {
                $this->assertAnotherAdmin($organization, $user);
            }

            $this->handOverQueues($organization, $user, $actor, $reason);

            RoleAssignment::query()
                ->where('user_id', $user->id)
                ->whereHas('virtualQueue', fn ($query) => $query->where('organization_id', $organization->id))
                ->delete();

            // A link seen by an administrator who is losing control of the account stops working.
            if ($locked->account_link_handed_over) {
                $this->links->revoke($locked);
                $locked->forceFill(['account_link_handed_over' => false])->save();
            }

            $membership->delete();
            AuditLog::record($actor, AuditAction::MemberRemoved, $user->email, $reason, $organization->id);
        }, 3);
    }

    /**
     * Whether the actor may act on the account itself on behalf of the organization.
     */
    public function mayControl(Organization $organization, User $user, User $actor): bool
    {
        if ($actor->is_super_admin) {
            return true;
        }

        return ! $user->is_super_admin
            && $user->memberships()->pluck('organization_id')->map(fn ($id) => (int) $id)->all() === [$organization->id];
    }

    /**
     * Runs the operation while the account row is locked, so the account cannot
     * join another organization between the check and the action.
     *
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function controlled(Organization $organization, User $user, User $actor, callable $operation): mixed
    {
        return DB::transaction(function () use ($organization, $user, $actor, $operation) {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->membership($organization, $locked);

            if (! $this->mayControl($organization, $locked, $actor)) {
                throw new UserAdministrationException('Heslo a pozvánku tohoto účtu spravuje správce platformy.');
            }

            return $operation();
        });
    }

    private function assertMayJoin(Organization $organization, User $user, User $actor): void
    {
        $this->demo->assertAccountChangeable($user);

        if ($user->memberships()->where('organization_id', $organization->id)->exists()) {
            throw new UserAdministrationException('Tento uživatel už je členem organizace.');
        }

        if ($actor->is_super_admin) {
            return;
        }

        if (! $user->isActive()) {
            throw new UserAdministrationException('Tento účet nelze přidat. Obraťte se na správce platformy.');
        }

        // Nobody has proven they own the mailbox, so somebody else may know the password.
        if (! $user->activation_pending && $user->email_verified_at === null) {
            throw new UserAdministrationException('Účet s tímto e-mailem existuje, ale jeho e-mail není ověřený. Požádejte uživatele, ať si přes „Zapomněli jste heslo?“ nastaví nové heslo, nebo se obraťte na správce platformy.');
        }
    }

    private function membership(Organization $organization, User $user): Membership
    {
        return Membership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->firstOrFail();
    }

    private function assertAnotherAdmin(Organization $organization, User $user): void
    {
        $working = fn (User $candidate): bool => $candidate->isActive() && ! $candidate->activation_pending;

        // Removing an admin who could not work anyway takes nothing away.
        if (! $working($user)) {
            return;
        }

        $others = Membership::query()
            ->where('organization_id', $organization->id)
            ->where('role', OrganizationRole::Admin)
            ->where('user_id', '!=', $user->id)
            ->whereHas('user', fn ($query) => $query->whereNull('deactivated_at')->where('activation_pending', false))
            ->exists();

        if (! $others) {
            throw new UserAdministrationException('Toto je poslední správce organizace. Nejprve jmenujte dalšího.');
        }
    }

    /**
     * Queues must not stay owned by somebody outside the organization.
     */
    private function handOverQueues(Organization $organization, User $user, User $actor, string $reason): void
    {
        $queues = VirtualQueue::query()->inOrganization($organization->id)->where('user_id', $user->id)->get();

        if ($queues->isEmpty()) {
            return;
        }

        $admins = Membership::query()
            ->where('organization_id', $organization->id)
            ->where('role', OrganizationRole::Admin)
            ->where('user_id', '!=', $user->id)
            ->whereHas('user', fn ($query) => $query->whereNull('deactivated_at'))
            ->orderBy('id')
            ->pluck('user_id');

        $successor = $admins->contains($actor->id) ? $actor : User::query()->whereKey($admins->first())->first();

        if ($successor === null) {
            throw new UserAdministrationException('Uživatel vlastní fronty. Nejprve organizaci přiřaďte správce, který je převezme.');
        }

        foreach ($queues as $queue) {
            $queue->update(['user_id' => $successor->id]);
            AuditLog::record($actor, AuditAction::OwnershipTransferred, "{$queue->name} -> {$successor->email}", $reason, $organization->id);
        }
    }
}
