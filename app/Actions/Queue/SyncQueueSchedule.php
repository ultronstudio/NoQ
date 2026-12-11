<?php

namespace App\Actions\Queue;

use App\Actions\Organizations\ChangeOrganizationStatus;
use App\Enums\OrganizationStatus;
use App\Enums\QueueSessionStatus;
use App\Exceptions\Queue\QueueDomainException;
use App\Models\QueueSession;
use App\Models\VirtualQueue;
use Illuminate\Support\Facades\DB;

/**
 * Brings an automatically scheduled queue to the state its time settings
 * call for. Idempotent, so it is safe to run both from the Laravel scheduler
 * (noq:sync-schedules) and lazily from web requests, which keeps the app
 * correct on hosting without cron.
 */
final class SyncQueueSchedule
{
    public function __invoke(VirtualQueue $virtualQueue): void
    {
        $organization = $virtualQueue->organization;

        if (! $organization->isOperational()) {
            // The first visit after the pilot ended stops it, with or without cron.
            if ($organization->status === OrganizationStatus::Active) {
                app(ChangeOrganizationStatus::class)->endExpiredPilot($organization);
            }

            return;
        }

        $active = $virtualQueue->activeSession()->first();

        if ($active !== null) {
            (new ExpireCalledEntries)($active);
        }

        if (! $virtualQueue->auto_session || $virtualQueue->isArchived() || ! $this->needsChange($virtualQueue)) {
            return;
        }

        DB::transaction(function () use ($virtualQueue) {
            $locked = VirtualQueue::query()->whereKey($virtualQueue->getKey())->lockForUpdate()->with('openingHours')->first();

            if ($locked === null || ! $locked->auto_session || $locked->isArchived()) {
                return;
            }

            $active = $locked->activeSession()->first();

            if ($active !== null && $this->shouldClose($locked, $active)) {
                try {
                    (new CloseQueueSession)($active, null);
                    $active = null;
                } catch (QueueDomainException) {
                    // Someone is still being served; a later sync closes the run.
                }
            }

            if ($active === null && $this->shouldOpen($locked)) {
                try {
                    (new OpenQueueSession)($locked, null);
                } catch (QueueDomainException) {
                    // E.g. a one-time queue that has already had its run.
                }
            }
        });
    }

    private function needsChange(VirtualQueue $virtualQueue): bool
    {
        $active = $virtualQueue->activeSession()->first();

        return $active === null ? $this->shouldOpen($virtualQueue) : $this->shouldClose($virtualQueue, $active);
    }

    private function shouldClose(VirtualQueue $virtualQueue, QueueSession $active): bool
    {
        $end = $virtualQueue->schedule()->lastWindowEndAtOrBefore(now());

        return $end !== null && $active->opened_at < $end;
    }

    private function shouldOpen(VirtualQueue $virtualQueue): bool
    {
        $window = $virtualQueue->schedule()->windowAt(now());

        if ($window === null) {
            return false;
        }

        // A run that already existed in this window (e.g. closed by hand) is not reopened.
        $sessions = $virtualQueue->sessions();

        if ($window['from'] !== null) {
            $from = $window['from']->utc();
            $sessions->where(fn ($query) => $query
                ->where('opened_at', '>=', $from)
                ->orWhere('closed_at', '>=', $from)
                ->orWhere('status', '!=', QueueSessionStatus::Closed));
        }

        return ! $sessions->exists();
    }
}
