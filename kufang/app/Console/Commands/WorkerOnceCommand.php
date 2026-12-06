<?php

namespace App\Console\Commands;

use App\Domain\Jobs\Worker;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\DatabaseFailure;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Console\Command;
use Illuminate\Database\LostConnectionException;
use PDOException;

final class WorkerOnceCommand extends Command
{
    protected $signature = 'kufang:worker-once {jobId?}';

    protected $description = 'Claim and process one available outbox job';

    public function handle(): int
    {
        $id = null;
        try {
            $argument = $this->argument('jobId');
            $id = $argument === null ? null : Wire::normalize($argument, 'event');
            $explicit = $id !== null || ExecutionContext::for(new Store)->option('P3B_WORKER_CLOCK') !== null;
            $worker = new Worker(explicit: $explicit);
            if ($id === null) {
                $worker->poll();
            } else {
                $worker->once($id);
            }

            return self::SUCCESS;
        } catch (ApiError $error) {
            fwrite(STDERR, $error->error.PHP_EOL);

            return self::FAILURE;
        } catch (PDOException|LostConnectionException $error) {
            DatabaseFailure::report($error, 'worker-once', $id);

            return self::FAILURE;
        }
    }
}
