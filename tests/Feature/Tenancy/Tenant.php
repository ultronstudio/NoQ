<?php

namespace Tests\Feature\Tenancy;

use App\Models\Organization;
use App\Models\QueueSession;
use App\Models\RoleAssignment;
use App\Models\ServicePoint;
use App\Models\User;
use App\Models\VirtualQueue;

final readonly class Tenant
{
    public function __construct(
        public Organization $organization,
        public User $admin,
        public User $owner,
        public User $worker,
        public VirtualQueue $queue,
        public ServicePoint $point,
        public RoleAssignment $assignment,
        public QueueSession $session,
    ) {}
}
