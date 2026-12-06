<?php

namespace App\Console\Commands;

use App\Domain\Notifications\DigestSchedule;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Console\Command;

final class ScheduleExpiryDigestCommand extends Command
{
    protected $signature = 'kufang:expiry-digest';

    protected $description = 'Queue daily expiry notices for opted-in accounts';

    public function handle(): int
    {
        $store = new Store;
        $override = ExecutionContext::for($store)->option('P3B_WORKER_CLOCK');
        $now = $override === null || $override === 'real'
            ? (new ExecutionContext($store))->now()
            : Wire::normalize($override, 'instant');
        $store->db->transaction(function () use ($store, $now): void {
            $store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $store->db->statement('SET LOCAL ROLE kufang_worker');
            DigestSchedule::schedule($store, $now);
        }, attempts: 3);

        return self::SUCCESS;
    }
}
