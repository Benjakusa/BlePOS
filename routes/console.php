<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('platform:expire-approvals')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('platform:backup')->dailyAt('01:00')->withoutOverlapping();
Schedule::command('platform:backup-prune')->dailyAt('02:00')->withoutOverlapping();
Schedule::command('platform:bill-perpetual-services')->dailyAt('02:30')->withoutOverlapping();

Schedule::command('health:heartbeat')->everyMinute()->withoutOverlapping();
Schedule::command('health:check')->everyMinute()->withoutOverlapping();

Schedule::command('inventory:release-reusable-products')->everyMinute()->withoutOverlapping();
Schedule::command('audit:reconcile-inventory')->hourly()->withoutOverlapping();
Schedule::command('audit:reconcile-cash-shifts')->hourly()->withoutOverlapping();
Schedule::command('mpesa:expire-pending-transactions')->everyMinute()->withoutOverlapping();
Schedule::command('mpesa:report-unsettled-sales')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('sms:send-gym-expiry-reminders')->everyTenMinutes()->withoutOverlapping();

Schedule::command('printing:mark-overdue')->hourly()->withoutOverlapping();
Schedule::command('printing:retry-fiscalization')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('printing:reconcile-payments')->hourly()->withoutOverlapping();
Schedule::command('etims:replay-failed-submissions')->everyFifteenMinutes()->withoutOverlapping();
