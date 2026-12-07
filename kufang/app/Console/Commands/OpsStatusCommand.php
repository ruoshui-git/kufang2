<?php

namespace App\Console\Commands;

use App\Domain\Ops\OpsStatus;
use Illuminate\Console\Command;

final class OpsStatusCommand extends Command
{
    protected $signature = 'kufang:ops-status {--json : Output the status JSON on one line}';

    protected $description = 'Read local operational health and alert conditions';

    public function handle(): int
    {
        $flags = JSON_THROW_ON_ERROR | ($this->option('json') ? 0 : JSON_PRETTY_PRINT);
        $webStorageReady = null;
        if (config('database.connections.pgsql.username') === 'kufang_operator') {
            $webStorageReady = match (config('ops.web_storage_ready')) {
                '1' => true,
                '0' => false,
                default => null,
            };
        }
        $this->line(json_encode(OpsStatus::snapshot($webStorageReady), $flags));

        return self::SUCCESS;
    }
}
