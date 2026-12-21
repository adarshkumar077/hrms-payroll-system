<?php

namespace App\Console\Commands;

use App\Services\Attendance\AttendanceMediaPurge;
use Illuminate\Console\Command;

/** Nightly retention: delete selfies and GPS fields older than attendance.retention_months (default 6). */
class AttendancePurgeMedia extends Command
{
    protected $signature = 'attendance:purge-media';

    protected $description = 'Delete attendance selfies and GPS/location fields older than the retention period (status, times and hours are kept)';

    public function handle(AttendanceMediaPurge $purge): int
    {
        $r = $purge->run();
        $this->info("Purged media from {$r['records']} record(s), {$r['punches']} punch(es), {$r['files']} selfie file(s), {$r['auditLogs']} audit snapshot(s)");

        return self::SUCCESS;
    }
}
