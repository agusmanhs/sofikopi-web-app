<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('media:sync-pending')->everyTenMinutes()->withoutOverlapping();
Schedule::command('media:backup-copy')->weeklyOn(0, '03:00')->withoutOverlapping()->runInBackground();

// Backup otomatis dinonaktifkan — Admin menjalankan backup manual dari UI
// Schedule::command('backup:run --only-db')->dailyAt('02:00');
// Schedule::command('backup:clean')->dailyAt('01:30');
