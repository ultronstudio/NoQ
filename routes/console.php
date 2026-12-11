<?php

use App\Enums\Instance;
use Illuminate\Support\Facades\Schedule;

// Web requests sync automatic queues too; cron makes it happen without traffic.
Schedule::command('noq:sync-schedules')->everyMinute()->withoutOverlapping();

Schedule::command('noq:demo-reset --if-due')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->when(fn (): bool => Instance::configured() === Instance::Demo && config('noq.demo.reset_enabled') === true);
