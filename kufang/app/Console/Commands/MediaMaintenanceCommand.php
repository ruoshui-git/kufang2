<?php

namespace App\Console\Commands;

use App\Domain\Media\MediaRetention;
use App\Domain\Media\MediaWork;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Console\Command;

final class MediaMaintenanceCommand extends Command
{
    protected $signature = 'kufang:media-maintenance';

    protected $description = 'Schedule item image previews and eligible media cleanup.';

    public function handle(): int
    {
        $store = new Store;
        $store->db->transaction(function () use ($store): void {
            $store->db->statement('SET LOCAL ROLE kufang_worker');
            $context = ExecutionContext::for($store);
            $override = $context->option('P3B_WORKER_CLOCK');
            $now = $override === null ? $context->now() : Wire::normalize($override, 'instant');
            MediaWork::backfill($store, $now);
            MediaWork::scheduleCleanup($store, $now, MediaRetention::configuredHorizon());
        });

        return self::SUCCESS;
    }
}
