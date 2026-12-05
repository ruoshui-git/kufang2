<?php

namespace App\Testing;

use App\Domain\Shared\ExecutionContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use PDOException;
use RuntimeException;

final class TestServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! $this->hasDisposableDatabase('pgsql')
            || (config('database.connections.draft_worker.username') && ! $this->hasDisposableDatabase('draft_worker'))) {
            $profile = getenv('P3B_PROFILE') ?: config('kufang.profile');
            throw new RuntimeException("$profile requires a disposable database");
        }
        $this->app->bind(ExecutionContext::class, TestExecutionContext::class);
        if (config('kufang.cursor_key') === null) {
            config(['kufang.cursor_key' => str_repeat('0', 64)]);
        }
    }

    private function hasDisposableDatabase(string $connection): bool
    {
        try {
            // Only a bootstrap-owned namespace can serve as the marker.
            return DB::connection($connection)->scalar(<<<'SQL'
                SELECT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_namespace AS namespace
                    JOIN pg_catalog.pg_roles AS owner ON owner.oid = namespace.nspowner
                    WHERE namespace.nspname = 'kufang_disposable' AND owner.rolname = 'kufang_bootstrap'
                )
                SQL) === true;
        } catch (PDOException) {
            return false;
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([TestMediaCommand::class]);
        }
    }
}
