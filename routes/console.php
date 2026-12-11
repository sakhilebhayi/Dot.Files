<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// R-27: the trash empties itself of records older than the 30-day holding window. Paused by the owner's cron order
// (config/dot_cron.php) while only email work runs; the app also purges opportunistically (App\Services\TrashPurge).
Schedule::command('files:purge-trash')->dailyAt('03:40');
// Digital office, O5: share requests and activity to review, sent to each company's InfoDot office every hour.
Schedule::command('files:report-activity')->hourlyAt(27)->withoutOverlapping(30)->onOneServer();
