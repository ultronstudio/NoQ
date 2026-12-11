<?php

namespace App\Actions\Organizations;

use App\Actions\Queue\CloseQueueSession;
use App\Actions\Queue\Concerns\TransitionsQueueEntryStatus;
use App\Enums\AuditAction;
use App\Enums\OrganizationStatus;
use App\Enums\QueueEntryStatus;
use App\Enums\QueueSessionStatus;
use App\Enums\StatusChangeActor;
use App\Exceptions\UserAdministrationException;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\QueueSession;
use App\Models\User;
use App\Models\VirtualQueue;
use App\Support\DemoGuard;
use Illuminate\Support\Facades\DB;

/**
 * Activates, suspends or archives an organization. Nothing is ever deleted.
 *
 * Stopping must leave no visitor in limbo: whoever is being served is
 * completed and a pending call is cancelled. Suspension then pauses the runs,
 * so waiting tickets survive; archiving closes them and says so to everyone
 * still waiting. Every ticket change is recorded in its history.
 */
final class ChangeOrganizationStatus
{
    use TransitionsQueueEntryStatus;

    public function __construct(private readonly DemoGuard $demo) {}

    /**
     * @param  User|null  $actor  Null when the system ends an expired pilot.
     */
    public function __invoke(Organization $organization, OrganizationStatus $to, ?User $actor, string $reason): void
    {
        $this->demo->assertOrganizationChangeable($organization);

        DB::transaction(function () use ($organization, $to, $actor, $reason): void {
            $locked = Organization::query()->lockForUpdate()->findOrFail($organization->id);

            if ($locked->status === $to) {
                return;
            }

            if ($to === OrganizationStatus::Active && $locked->pilotHasEnded()) {
                throw new UserAdministrationException('Pilotní provoz už skončil. Nejprve prodlužte jeho datum.');
            }

            if ($to !== OrganizationStatus::Active) {
                $this->stopOperation($locked, $to, $actor, $reason);
            }

            $locked->forceFill(['status' => $to])->save();
            $organization->setRawAttributes($locked->getAttributes(), sync: true);

            $action = match ($to) {
                OrganizationStatus::Active => AuditAction::OrganizationActivated,
                OrganizationStatus::Suspended => AuditAction::OrganizationSuspended,
                OrganizationStatus::Archived => AuditAction::OrganizationArchived,
            };

            AuditLog::record($actor, $action, $locked->name, $reason, null);
            AuditLog::record($actor, $action, $locked->name, $reason, $locked->id);
        }, 3);
    }

    public function endExpiredPilot(Organization $organization): void
    {
        if ($organization->status === OrganizationStatus::Active && $organization->pilotHasEnded()) {
            $this($organization, OrganizationStatus::Suspended, null, 'Skončil pilotní provoz.');
        }
    }

    private function stopOperation(Organization $organization, OrganizationStatus $to, ?User $actor, string $reason): void
    {
        $note = $to === OrganizationStatus::Archived ? 'Provoz organizace byl ukončen.' : 'Provoz organizace byl pozastaven.';

        // Queue rows first (the order every queue action locks in), so no run opens meanwhile.
        $queueIds = VirtualQueue::query()->inOrganization($organization->id)->orderBy('id')->lockForUpdate()->pluck('id');

        $sessions = QueueSession::query()
            ->whereIn('virtual_queue_id', $queueIds)
            ->where('status', '!=', QueueSessionStatus::Closed)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($sessions as $session) {
            foreach ($session->entries()->whereIn('status', QueueEntryStatus::occupying())->get() as $entry) {
                $this->transition(
                    entry: $entry,
                    to: $entry->status === QueueEntryStatus::Serving ? QueueEntryStatus::Completed : QueueEntryStatus::Cancelled,
                    actor: StatusChangeActor::System,
                    changedBy: $actor,
                    reason: $note,
                );
            }

            if ($to === OrganizationStatus::Archived) {
                (new CloseQueueSession)($session, $actor, $note);
            } else {
                $session->update(['status' => QueueSessionStatus::Paused]);
            }
        }
    }
}
