<?php

namespace App\Console\Commands;

use App\Domain\Shared\Store;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class SchedulerTickCommand extends Command
{
    protected $signature = 'kufang:scheduler-tick';

    protected $description = 'Run scheduled upkeep and record a successful tick';

    public function handle(): int
    {
        try {
            $media = $this->call(MediaMaintenanceCommand::class);
        } catch (\Throwable $error) {
            // Digest scheduling already ran independently of media upkeep.
            report($error);
            $media = self::FAILURE;
        }
        $digest = $this->call(ScheduleExpiryDigestCommand::class);
        if ($media !== self::SUCCESS || $digest !== self::SUCCESS) {
            return self::FAILURE;
        }

        $store = new Store;
        $store->db->transaction(static function () use ($store): void {
            $store->db->statement('SET LOCAL ROLE kufang_worker');
            $store->table('scheduler_heartbeat')->upsert(
                ['singleton' => true, 'succeeded_at' => DB::raw('clock_timestamp()')], ['singleton'], ['succeeded_at'],
            );
        });

        return self::SUCCESS;
    }
}
