<?php

use App\Console\AccountLifecycleCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

foreach (['password-reset', 'account-disable', 'account-enable'] as $operation) {
    Artisan::registerCommand(new AccountLifecycleCommand($operation));
}

Schedule::command('kufang:worker-once')->everySecond()->withoutOverlapping(2);
