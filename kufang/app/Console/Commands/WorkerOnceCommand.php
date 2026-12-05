<?php

namespace App\Console\Commands;

use App\Domain\Jobs\Worker;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use Illuminate\Console\Command;

final class WorkerOnceCommand extends Command
{
    protected $signature = 'kufang:worker-once {jobId?}';

    protected $description = 'Claim and process one available outbox job';

    public function handle(): int
    {
        try {
            $id = $this->argument('jobId');
            $worker = new Worker(explicit: $id !== null);
            if ($id === null) {
                $worker->poll();
            } else {
                $worker->once(Wire::normalize($id, 'event'));
            }

            return self::SUCCESS;
        } catch (ApiError $error) {
            fwrite(STDERR, $error->error.PHP_EOL);

            return self::FAILURE;
        }
    }
}
