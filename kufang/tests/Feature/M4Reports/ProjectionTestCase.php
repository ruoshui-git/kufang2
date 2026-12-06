<?php

namespace Tests\Feature\M4Reports;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Tests\TestCase;

abstract class ProjectionTestCase extends TestCase
{
    public function createApplication(): Application
    {
        $app = require Application::inferBasePath().'/bootstrap/app.php';
        // The disposable test service supplies its configuration through environment variables.
        $app->useEnvironmentPath('/dev')->loadEnvironmentFrom('null');
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
