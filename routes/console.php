<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled tasks
|--------------------------------------------------------------------------
|
| Run "php artisan schedule:work" locally, or add one cron entry on the
| server: * * * * * php /path-to-project/artisan schedule:run
|
*/

// Map routes: work out the main-road path between stops (new routes, or legs that failed earlier).
Schedule::command('transport:warm-routes')->dailyAt('03:30')->withoutOverlapping();

// Approved route changes take effect on their date, before that day's trips are built.
Schedule::command('route-changes:apply')->dailyAt('04:30')->withoutOverlapping();

// Automatic trip scheduling: build today's trips before the morning run.
Schedule::command('trips:generate')->dailyAt('05:00')->withoutOverlapping();

// Delay alerts: look for late buses every minute.
Schedule::command('trips:check-delays')->everyMinute()->withoutOverlapping();

// Monthly billing: invoice every rider on the 1st of the month.
Schedule::command('billing:generate-invoices')->monthlyOn(1, '06:00');

// Overdue suspension: suspend or restore service once a day.
Schedule::command('billing:enforce-suspensions')->dailyAt('07:00');

// Reminders for unpaid invoices: before the due date, on it, a week late and the day before suspension.
Schedule::command('billing:send-reminders')->dailyAt('08:00');

// GPS pings pile up at one per bus every few seconds: keep a month, then delete.
Schedule::command('tracking:prune-pings')->dailyAt('02:30');
