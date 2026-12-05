<?php

namespace App\Console\Commands;

use App\Domain\Jobs\Worker;
use App\Domain\Shared\Wire;
use Illuminate\Console\Command;

final class WorkerHeartbeatCommand extends Command
{
    protected $signature = 'kufang:worker-heartbeat {jobId} {token} {--explicit}';

    protected $hidden = true;

    public function handle(): int
    {
        (new Worker(explicit: (bool) $this->option('explicit')))->heartbeat(
            Wire::normalize($this->argument('jobId'), 'event'),
            Wire::normalize($this->argument('token'), 'uuid'),
        );

        return self::SUCCESS;
    }
}
