<?php

namespace App\Testing;

use App\Domain\Shared\ExecutionContext;
use Illuminate\Support\ServiceProvider;

final class TestServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ExecutionContext::class, TestExecutionContext::class);
        if (config('kufang.cursor_key') === null) {
            config(['kufang.cursor_key' => str_repeat('0', 64)]);
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([TestMediaCommand::class]);
        }
    }
}
