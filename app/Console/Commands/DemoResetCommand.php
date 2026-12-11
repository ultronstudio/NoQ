<?php

namespace App\Console\Commands;

use App\Support\Demo\DemoReset;
use Illuminate\Console\Command;
use RuntimeException;

class DemoResetCommand extends Command
{
    protected $signature = 'noq:demo-reset
        {--initialize : Claim an empty database for the demo and seed it}
        {--if-due : Do nothing unless the configured interval has passed}';

    protected $description = 'Restore the public demo instance to its initial data';

    public function handle(DemoReset $reset): int
    {
        try {
            if ($this->option('initialize')) {
                $reset->initialize();
            } elseif ($this->option('if-due') && ! $reset->isDue()) {
                return self::SUCCESS;
            } else {
                $reset->run();
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Demonstrační data byla obnovena.');

        return self::SUCCESS;
    }
}
