<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ── attendance (Node @Cron, Asia/Kolkata): 21:00 auto-checkout + hourly catch-up at :08 ──
// Needs one cPanel cron:  * * * * * php artisan schedule:run
Schedule::command('attendance:system-logout')->dailyAt('21:00')->timezone('Asia/Kolkata');
Schedule::command('attendance:system-logout')->cron('8 * * * *')->timezone('Asia/Kolkata');
