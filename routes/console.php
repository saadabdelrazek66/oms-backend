<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('plans:auto-duplicate')->dailyAt('01:00');

Schedule::command('archive:run-auto')
    ->dailyAt('02:30')
    ->timezone((string) config('subscriptions.scheduler.timezone', 'Africa/Cairo'))
    ->withoutOverlapping();

Schedule::command('subscriptions:check-expiries --queue')
    ->dailyAt((string) config('subscriptions.scheduler.daily_check_time', '08:00'))
    ->timezone((string) config('subscriptions.scheduler.timezone', 'Africa/Cairo'))
    ->withoutOverlapping();

Schedule::command('attendance:dispatch-presence --scheduled')
    ->everyFiveMinutes()
    ->timezone((string) config('subscriptions.scheduler.timezone', 'Africa/Cairo'))
    ->withoutOverlapping();

Schedule::command('attendance:sweep --close-only')
    ->hourly()
    ->timezone((string) config('subscriptions.scheduler.timezone', 'Africa/Cairo'))
    ->withoutOverlapping();

Schedule::command('attendance:sweep')
    ->dailyAt('01:15')
    ->timezone((string) config('subscriptions.scheduler.timezone', 'Africa/Cairo'))
    ->withoutOverlapping();

Schedule::command('performance:sweep-overdue')
    ->dailyAt('02:00')
    ->timezone((string) config('subscriptions.scheduler.timezone', 'Africa/Cairo'))
    ->withoutOverlapping();

Schedule::command('performance:snapshot-month --lock')
    ->monthlyOn(1, '03:00')
    ->timezone((string) config('subscriptions.scheduler.timezone', 'Africa/Cairo'))
    ->withoutOverlapping();
