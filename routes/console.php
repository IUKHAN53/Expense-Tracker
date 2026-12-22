<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Refresh FX reference rates once a day (the provider updates ~daily).
// In-process: cron has no PATH, so Schedule::command() would start the server's default PHP 8.2 and fail.
Schedule::call(fn () => Artisan::call('fx:refresh') === 0)
    ->name('fx:refresh')->dailyAt('04:30')->withoutOverlapping();
