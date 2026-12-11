<?php

namespace App\Console\Commands;

use App\Actions\Queue\ExpireCalledEntries;
use App\Actions\Queue\SyncQueueSchedule;
use App\Models\VirtualQueue;
use Illuminate\Console\Command;

class SyncSchedules extends Command
{
    protected $signature = 'noq:sync-schedules';

    protected $description = 'Expire overdue calls and open or close automatically scheduled runs';

    public function handle(SyncQueueSchedule $sync, ExpireCalledEntries $expire): int
    {
        $expire();

        VirtualQueue::query()
            ->where('auto_session', true)
            ->whereNull('archived_at')
            ->with('openingHours')
            ->lazyById()
            ->each(fn (VirtualQueue $queue) => $sync($queue));

        return self::SUCCESS;
    }
}
