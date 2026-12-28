<?php

namespace App\Console\Commands;

use App\Services\Attendance\AttendanceService;
use Illuminate\Console\Command;

/** Auto Checkout: closes open IN records past their 9:00 PM Asia/Kolkata deadline (Node @Cron jobs). */
class AttendanceSystemLogout extends Command
{
    protected $signature = 'attendance:system-logout';

    protected $description = 'Close open attendance records whose 9:00 PM Asia/Kolkata deadline has passed';

    public function handle(AttendanceService $attendance): int
    {
        $r = $attendance->applySystemLogouts();
        $this->info("Auto-checkout scanned {$r['scanned']}, closed {$r['closed']} record(s)");

        return self::SUCCESS;
    }
}
