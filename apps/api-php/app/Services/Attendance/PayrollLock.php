<?php

namespace App\Services\Attendance;

use App\Exceptions\ApiException;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Attendance lock (docs/ATTENDANCE-PAYROLL-RULES.md §8): once the month's payroll run is APPROVED or
 * LOCKED, nobody can change that month's attendance (HR correction, manual mark, employee punch,
 * leave rows). Reopen / regenerate the run first.
 */
final class PayrollLock
{
    public static function isLocked(string $companyId, int $year, int $month): bool
    {
        return DB::table('payroll_runs')->where('company_id', $companyId)->where('year', $year)->where('month', $month)
            ->whereIn('status', ['APPROVED', 'LOCKED'])->exists();
    }

    /** @param string|DateTimeInterface $date a date key (Y-m-d) or a day (its UTC calendar date, like attendance_records.date) */
    public static function assertOpen(string $companyId, string|DateTimeInterface $date): void
    {
        $d = is_string($date) ? CarbonImmutable::parse(substr($date, 0, 10), 'UTC') : Tz::utc($date);
        if (self::isLocked($companyId, $d->year, $d->month)) {
            throw new ApiException(409, 'Payroll for '.$d->format('F Y').' is approved/locked; attendance can no longer be changed', 'PAYROLL_LOCKED');
        }
    }
}
