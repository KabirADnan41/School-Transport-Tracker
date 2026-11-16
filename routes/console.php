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

// Automatic trip scheduling: build today's trips before the morning run.
Schedule::command('trips:generate')->dailyAt('05:00')->withoutOverlapping();

// Delay alerts: look for late buses every minute.
Schedule::command('trips:check-delays')->everyMinute()->withoutOverlapping();

// Monthly billing: invoice every rider on the 1st of the month.
Schedule::command('billing:generate-invoices')->monthlyOn(1, '06:00');

// Overdue suspension: suspend or restore service once a day.
Schedule::command('billing:enforce-suspensions')->dailyAt('07:00');
