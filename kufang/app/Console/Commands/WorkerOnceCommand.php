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
    private const POLLS_PER_BOOT = 100;

    protected $signature = 'kufang:worker-once {jobId?} {--loop : Poll once a second between jobs}';

    protected $description = 'Claim and process one available outbox job per poll';

    public function handle(): int
    {
        $id = null;
        try {
            $argument = $this->argument('jobId');
            $id = $argument === null ? null : Wire::normalize($argument, 'event');
            $loop = (bool) $this->option('loop');
            ApiError::require(! $loop || $id === null, 'INVALID_FIELD');
            $explicit = $id !== null || ExecutionContext::for(new Store)->option('P3B_WORKER_CLOCK') !== null;
            $worker = new Worker(explicit: $explicit);
            if ($loop) {
                $this->pollLoop($worker);
            } elseif ($id === null) {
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

    private function pollLoop(Worker $worker): void
    {
        $stopping = false;
        $stop = static function () use (&$stopping): void {
            $stopping = true;
        };
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);

        // The supervisor starts a fresh process after a bounded number of polls.
        for ($poll = 1; $poll <= self::POLLS_PER_BOOT && ! $stopping; $poll++) {
            $worker->poll();
            // The signal handler sets $stopping asynchronously during poll().
            // @phpstan-ignore booleanNot.alwaysTrue
            if ($poll < self::POLLS_PER_BOOT && ! $stopping) {
                sleep(1);
            }
        }
    }
}
