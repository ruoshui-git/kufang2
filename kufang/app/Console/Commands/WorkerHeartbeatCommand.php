<?php

namespace App\Console\Commands;

use App\Domain\Jobs\Worker;
use App\Domain\Shared\DatabaseFailure;
use App\Domain\Shared\Wire;
use Illuminate\Console\Command;
use Illuminate\Database\LostConnectionException;
use PDOException;

final class WorkerHeartbeatCommand extends Command
{
    protected $signature = 'kufang:worker-heartbeat {jobId} {token} {--explicit}';

    protected $hidden = true;

    public function handle(): int
    {
        $id = Wire::normalize($this->argument('jobId'), 'event');
        try {
            (new Worker(explicit: (bool) $this->option('explicit')))->heartbeat(
                $id, Wire::normalize($this->argument('token'), 'uuid'),
            );
        } catch (PDOException|LostConnectionException $error) {
            DatabaseFailure::report($error, 'worker-heartbeat', $id);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
