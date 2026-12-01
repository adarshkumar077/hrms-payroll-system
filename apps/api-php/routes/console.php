<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Auth: daily purge of OTP rows older than 7 days (Node: @Cron('30 3 * * *', Asia/Kolkata)).
Artisan::command('otp:purge', function (\App\Services\Otp\OtpService $otp) {
    $this->info('Purged '.$otp->purgeOldChallenges().' OTP challenge(s).');
})->purpose('Delete OTP challenges older than 7 days');
\Illuminate\Support\Facades\Schedule::command('otp:purge')->dailyAt('03:30')->timezone('Asia/Kolkata');
