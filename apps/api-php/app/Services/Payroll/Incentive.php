<?php

namespace App\Services\Payroll;

/** Port of apps/api/src/payroll/incentive.ts (attendance incentive for one employee-month). */
final class Incentive
{
    /**
     * Count the month's late marks / absences / half days / ULOB.
     *
     * @param  iterable<array{status:string,isLate?:?bool}|object>  $records
     * @return array{lateMarks:int,absentDays:int,halfDays:int,ulobDays:int}
     */
    public static function tallyMonthAttendance(iterable $records): array
    {
        $t = ['lateMarks' => 0, 'absentDays' => 0, 'halfDays' => 0, 'ulobDays' => 0];
        foreach ($records as $r) {
            $status = is_array($r) ? ($r['status'] ?? null) : $r->status;
            $late = is_array($r) ? ($r['isLate'] ?? null) : $r->is_late;
            if ($late) {
                $t['lateMarks']++;
            }
            match ($status) {
                'A' => $t['absentDays']++,
                'HD' => $t['halfDays']++,
                'ULOB' => $t['ulobDays']++,
                default => null,
            };
        }

        return $t;
    }

    /**
     * @param  array{lateMarks:int,absentDays:int,halfDays:int,ulobDays:int}  $t
     * @param  array{enabled:bool,amount:int|float,maxLateMarks:int|float,requireNoHalfDay:bool,requireNoAbsent:bool,requireNoUlob:bool}  $r
     */
    public static function isEligible(array $t, array $r): bool
    {
        if (! $r['enabled'] || $r['amount'] <= 0) {
            return false;
        }
        if ($t['lateMarks'] > $r['maxLateMarks']) {
            return false;
        }
        if ($r['requireNoHalfDay'] && $t['halfDays'] > 0) {
            return false;
        }
        if ($r['requireNoAbsent'] && $t['absentDays'] > 0) {
            return false;
        }
        if ($r['requireNoUlob'] && $t['ulobDays'] > 0) {
            return false;
        }

        return true;
    }
}
