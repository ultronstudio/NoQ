<?php

namespace App\Actions\Access;

use App\Enums\Role;
use App\Exceptions\Queue\QueueAdministrationException;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Models\VirtualQueue;
use Illuminate\Support\Facades\DB;

/**
 * Grants a delegated role on a queue. Authorization (who may grant which
 * role) stays with RoleAssignmentPolicy; this enforces data consistency.
 */
final class AssignRole
{
    public function __invoke(VirtualQueue $virtualQueue, User $user, Role $role, ?int $servicePointId): RoleAssignment
    {
        return DB::transaction(function () use ($virtualQueue, $user, $role, $servicePointId) {
            $queue = VirtualQueue::query()->whereKey($virtualQueue->getKey())->lockForUpdate()->firstOrFail();

            if ($queue->isArchived()) {
                throw QueueAdministrationException::because('Fronta je archivovaná.');
            }

            // Locked so that two queues cannot give the same person two counters at once.
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if (! $user->isActive()) {
                throw QueueAdministrationException::because('Deaktivovanému účtu nelze přidělit přístup.');
            }

            if (! $user->memberships()->where('organization_id', $queue->organization_id)->exists()) {
                throw QueueAdministrationException::because('Uživatel není členem této organizace.');
            }

            if ($role === Role::ServicePointWorker) {
                $exists = $servicePointId !== null && $virtualQueue->servicePoints()
                    ->whereKey($servicePointId)->whereNull('archived_at')->exists();

                if (! $exists) {
                    throw QueueAdministrationException::because('Vyberte obslužné místo patřící této frontě.');
                }
            } else {
                $servicePointId = null;
            }

            // The unique index does not cover NULL service points, so check here.
            $attributes = [
                'user_id' => $user->id,
                'role' => $role,
                'virtual_queue_id' => $virtualQueue->id,
                'service_point_id' => $servicePointId,
            ];

            if (RoleAssignment::query()->where($attributes)->exists()) {
                throw QueueAdministrationException::because('Tento uživatel už tuto roli má.');
            }

            if ($role === Role::ServicePointWorker) {
                $current = RoleAssignment::query()->atServicePoint()->where('user_id', $user->id)
                    ->whereHas('virtualQueue', fn ($query) => $query->where('organization_id', $queue->organization_id))
                    ->with(['virtualQueue', 'servicePoint'])->first();

                if ($current !== null) {
                    throw QueueAdministrationException::because(
                        "Uživatel už pracuje u místa „{$current->servicePoint?->name}“ ve frontě „{$current->virtualQueue->name}“.",
                    );
                }
            }

            return RoleAssignment::create($attributes);
        });
    }
}
