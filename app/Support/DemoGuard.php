<?php

namespace App\Support;

use App\Enums\Instance;
use App\Exceptions\Queue\QueueAdministrationException;
use App\Exceptions\UserAdministrationException;
use App\Models\Organization;
use App\Models\QueueSession;
use App\Models\User;
use App\Models\VirtualQueue;
use App\Support\Demo\DemoAccounts;

/**
 * Server-side restrictions of the shared public demo: the public accounts
 * stay usable and visitors cannot grow the database without bound. Every
 * method is a no-op on all other instances.
 */
class DemoGuard
{
    public function active(): bool
    {
        return Instance::current() === Instance::Demo;
    }

    public function protects(User $user): bool
    {
        return $this->active() && DemoAccounts::isDemoEmail($user->email);
    }

    public function assertAccountChangeable(User $user): void
    {
        if ($this->protects($user)) {
            throw new UserAdministrationException('Veřejné demonstrační účty nelze v demu měnit.');
        }
    }

    public function protectsOrganization(Organization $organization): bool
    {
        return $this->active() && $organization->slug === DemoAccounts::ORGANIZATION_SLUG;
    }

    public function assertOrganizationChangeable(Organization $organization): void
    {
        if ($this->protectsOrganization($organization)) {
            throw new UserAdministrationException('Demonstrační organizaci nelze v demu měnit.');
        }
    }

    public function assertOrganizationAllowed(): void
    {
        if ($this->reached('organizations', fn () => Organization::query()->count())) {
            throw new UserAdministrationException('Demo dosáhlo limitu počtu organizací. Obnoví se při dalším resetu.');
        }
    }

    public function assertSuperAdminGrantable(): void
    {
        if ($this->active()) {
            throw new UserAdministrationException('V demu nelze přidělovat superadministrátorská oprávnění.');
        }
    }

    public function assertUserAllowed(): void
    {
        if ($this->reached('users', fn () => User::query()->count())) {
            throw new UserAdministrationException('Demo dosáhlo limitu počtu účtů. Obnoví se při dalším resetu.');
        }
    }

    public function assertQueueAllowed(): void
    {
        $this->assertBelow('queues', fn () => VirtualQueue::query()->count());
    }

    public function assertServicePointAllowed(VirtualQueue $queue): void
    {
        $this->assertBelow('service_points_per_queue', fn () => $queue->servicePoints()->count());
    }

    public function assertSessionAllowed(VirtualQueue $queue): void
    {
        $this->assertBelow('sessions_per_queue', fn () => $queue->sessions()->count());
    }

    public function assertTicketAllowed(QueueSession $session): void
    {
        $this->assertBelow('tickets_per_session', fn () => $session->entries()->count());
    }

    /**
     * @param  callable(): int  $count
     */
    private function assertBelow(string $limit, callable $count): void
    {
        if ($this->reached($limit, $count)) {
            throw QueueAdministrationException::because('Demo dosáhlo limitu pro tuto operaci. Obnoví se při dalším resetu.');
        }
    }

    /**
     * @param  callable(): int  $count
     */
    private function reached(string $limit, callable $count): bool
    {
        return $this->active() && $count() >= config()->integer("noq.demo.limits.{$limit}");
    }
}
