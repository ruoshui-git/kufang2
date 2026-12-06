<?php

use App\Console\AccountCreateCommand;
use App\Console\AccountLifecycleCommand;
use App\Console\Commands\MediaMaintenanceCommand;
use App\Console\Commands\ScheduleExpiryDigestCommand;
use App\Console\IntakeTokenCommand;
use App\Console\PushKeysGenerateCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::registerCommand(new AccountCreateCommand);

foreach (['password-reset', 'account-disable', 'account-enable'] as $operation) {
    Artisan::registerCommand(new AccountLifecycleCommand($operation));
}

Artisan::registerCommand(new IntakeTokenCommand(true));
Artisan::registerCommand(new IntakeTokenCommand(false));

Schedule::command('kufang:worker-once')->everySecond()->withoutOverlapping(2);

Schedule::command(MediaMaintenanceCommand::class)->everyMinute()->withoutOverlapping(2);

if (class_exists(ScheduleExpiryDigestCommand::class)) {
    Schedule::command(ScheduleExpiryDigestCommand::class)->everyMinute()->withoutOverlapping(2);
}
if (class_exists(PushKeysGenerateCommand::class)) {
    Artisan::registerCommand(new PushKeysGenerateCommand);
}
