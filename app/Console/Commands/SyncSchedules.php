<?php

namespace App\Console\Commands;

use App\Actions\Organizations\ChangeOrganizationStatus;
use App\Actions\Queue\ExpireCalledEntries;
use App\Actions\Queue\SyncQueueSchedule;
use App\Enums\OrganizationStatus;
use App\Models\Organization;
use App\Models\VirtualQueue;
use Illuminate\Console\Command;

class SyncSchedules extends Command
{
    protected $signature = 'noq:sync-schedules';

    protected $description = 'Expire overdue calls and open or close automatically scheduled runs';

    public function handle(SyncQueueSchedule $sync, ExpireCalledEntries $expire, ChangeOrganizationStatus $status): int
    {
        // Every query below is limited to one organization at a time.
        Organization::query()
            ->where('status', OrganizationStatus::Active)
            ->lazyById()
            ->each(function (Organization $organization) use ($sync, $expire, $status): void {
                if ($organization->pilotHasEnded()) {
                    $status->endExpiredPilot($organization);

                    return;
                }

                $expire(organizationId: $organization->id);

                VirtualQueue::query()
                    ->inOrganization($organization->id)
                    ->where('auto_session', true)
                    ->whereNull('archived_at')
                    ->with('openingHours')
                    ->lazyById()
                    ->each(fn (VirtualQueue $queue) => $sync($queue->setRelation('organization', $organization)));
            });

        return self::SUCCESS;
    }
}
