<?php

namespace App\Providers;

use App\Testing\TestServiceProvider;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Private page responses must not be recorded by the Inertia debug tool.
        config(['inertia.devtools.enabled' => false]);
        $profile = getenv('P3B_PROFILE') ?: config('kufang.profile');
        if ($profile === 'production' && (config('kufang.hook_flag_present') || getenv('KUFANG_P3A_TEST_HOOKS') !== false)) {
            throw new RuntimeException('production refuses KUFANG_P3A_TEST_HOOKS');
        }
        if (in_array($profile, ['dev', 'production-test'], true) && config('kufang.test_hooks')) {
            if (! config('kufang.disposable')) {
                throw new RuntimeException("$profile requires a disposable stack");
            }
            $this->app->register(TestServiceProvider::class);
        }
    }
}
