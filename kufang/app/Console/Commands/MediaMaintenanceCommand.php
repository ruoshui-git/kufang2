<?php

namespace App\Console\Commands;

use App\Domain\Media\MediaWork;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use Illuminate\Console\Command;

final class MediaMaintenanceCommand extends Command
{
    protected $signature = 'kufang:media-maintenance';

    protected $description = 'Schedule item image previews and eligible media cleanup.';

    public function handle(): int
    {
        if (! class_exists(MediaWork::class)) {
            return self::SUCCESS;
        }

        $store = new Store;
        $store->db->transaction(function () use ($store): void {
            $store->db->statement('SET LOCAL ROLE kufang_worker');
            $now = (new ExecutionContext($store))->now();
            MediaWork::backfill($store, $now);
            $horizon = filter_var(config('media.retention_seconds'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($horizon !== false) {
                MediaWork::scheduleCleanup($store, $now, $horizon);
            }
        });

        return self::SUCCESS;
    }
}
