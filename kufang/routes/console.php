<?php

use App\Console\AccountCreateCommand;
use App\Console\AccountLifecycleCommand;
use App\Console\IntakeTokenCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::registerCommand(new AccountCreateCommand);

foreach (['password-reset', 'account-disable', 'account-enable'] as $operation) {
    Artisan::registerCommand(new AccountLifecycleCommand($operation));
}

Artisan::registerCommand(new IntakeTokenCommand(true));
Artisan::registerCommand(new IntakeTokenCommand(false));

Schedule::command('kufang:worker-once')->everySecond()->withoutOverlapping(2);
