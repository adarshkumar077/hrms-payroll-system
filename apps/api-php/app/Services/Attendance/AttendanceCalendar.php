<?php

namespace App\Services\Attendance;

use Carbon\CarbonImmutable;

/**
 * Port of attendance-calendar.ts: Sundays, last-Saturday WO and company holidays.
 * Holidays are plain arrays: id, name, date, type, isPaid, systemTag, dayStatus, repeatYearly.
 */
final class AttendanceCalendar
{
    public const LAST_SATURDAY_OVERRIDE_TAG = 'LAST_SATURDAY_OVERRIDE';

    public const WORKING_DAY_TAG = 'WORKING_DAY';

    public static function toDateKey(mixed $d): string
    {
        if ($d instanceof \DateTimeInterface) {
            return Tz::dateKey($d);
        }

        return substr((string) $d, 0, 10);
    }

    public static function lastSaturdayOfMonth(int $year, int $month): string
    {
        $last = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'UTC')->endOfMonth()->startOfDay();
        $back = ($last->dayOfWeek - 6 + 7) % 7;

        return $last->subDays($back)->format('Y-m-d');
    }

    /** @return array{date:string,name:string,isPaid:bool,holidayId?:?string} */
    public static function resolveLastSaturdayOff(int $year, int $month, array $holidays): array
    {
        $ym = sprintf('%04d-%02d', $year, $month);
        foreach ($holidays as $h) {
            if (($h['systemTag'] ?? null) !== self::LAST_SATURDAY_OVERRIDE_TAG) {
                continue;
            }
            if (! str_starts_with(self::toDateKey($h['date']), $ym)) {
                continue;
            }
            $name = (string) ($h['name'] ?? '');

            return [
                'date' => self::toDateKey($h['date']),
                'name' => $name !== '' ? $name : 'Last Saturday Weekly Off',
                'isPaid' => ($h['isPaid'] ?? true) !== false,
                'holidayId' => $h['id'] ?? null,
            ];
        }

        return ['date' => self::lastSaturdayOfMonth($year, $month), 'name' => 'Last Saturday Weekly Off', 'isPaid' => true];
    }

    /** Project holidays into a year/month, incl. repeatYearly entries of any original year. */
    public static function holidaysForMonth(array $holidays, int $year, int $month): array
    {
        $out = [];
        $seen = [];
        foreach ($holidays as $h) {
            $key = self::toDateKey($h['date']);
            $parts = explode('-', $key);
            $hm = (int) ($parts[1] ?? 0);
            $hd = (int) ($parts[2] ?? 0);
            $inMonth = $hm === $month && str_starts_with($key, $year.'-');
            $repeatInMonth = ! empty($h['repeatYearly']) && $hm === $month;
            if (! $inMonth && ! $repeatInMonth) {
                continue;
            }
            $projected = $inMonth ? $key : sprintf('%04d-%02d-%02d', $year, $month, $hd);
            if (isset($seen[$projected])) {
                continue;
            }
            $seen[$projected] = true;
            $out[] = array_merge($h, ['date' => $projected]);
        }

        return $out;
    }

    /**
     * @param  array{dateKey:string,utcDay:int,holiday:?array,lastSaturday:array,hasCheckIn:bool}  $o
     * @return array{autoStatus:?string,holidayName:?string,paid:bool,holidayType:?string}
     */
    public static function resolveCalendarDay(array $o): array
    {
        $dateKey = $o['dateKey'];
        $holiday = $o['holiday'] ?? null;
        $lastSaturday = $o['lastSaturday'];
        $hasCheckIn = (bool) $o['hasCheckIn'];

        $holidayName = null;
        $holidayType = null;
        $paid = true;
        $autoStatus = null;

        $tag = $holiday['systemTag'] ?? null;
        $dayStatus = strtoupper((string) ($holiday['dayStatus'] ?? ''));
        $isSunday = $o['utcDay'] === 0;
        $isLastSaturday = $dateKey === $lastSaturday['date'];

        if ($holiday && ($tag === self::WORKING_DAY_TAG || $dayStatus === 'WORK')) {
            $holidayName = ($holiday['name'] ?? '') !== '' ? $holiday['name'] : 'Working Day';
            $holidayType = 'WORKING_DAY';
            $paid = ($holiday['isPaid'] ?? true) !== false;
            if (($isSunday || $isLastSaturday) && ! $hasCheckIn) {
                return ['autoStatus' => 'WO', 'holidayName' => 'Weekly Off', 'paid' => true, 'holidayType' => 'WEEKLY_OFF'];
            }

            return ['autoStatus' => null, 'holidayName' => $holidayName, 'paid' => $paid, 'holidayType' => $holidayType];
        }

        if ($holiday && $tag === self::LAST_SATURDAY_OVERRIDE_TAG && self::toDateKey($holiday['date']) === $dateKey) {
            $holidayName = ($holiday['name'] ?? '') !== '' ? $holiday['name'] : $lastSaturday['name'];
            $holidayType = $holiday['type'] ?? null;
            $paid = ($holiday['isPaid'] ?? true) !== false;
            $autoStatus = 'WO';
        } elseif ($holiday && $tag !== self::LAST_SATURDAY_OVERRIDE_TAG) {
            $holidayName = $holiday['name'] ?? null;
            $holidayType = $holiday['type'] ?? null;
            $paid = ($holiday['isPaid'] ?? true) !== false;
            if ($dayStatus === 'WO') {
                $autoStatus = 'WO';
            } elseif ($dayStatus === 'HD') {
                $autoStatus = 'HD';
            } else {
                $autoStatus = 'PH';
            }
        } elseif ($isSunday) {
            $holidayName = 'Weekly Off';
            $holidayType = 'WEEKLY_OFF';
            $paid = true;
            $autoStatus = 'WO';
        } elseif ($isLastSaturday) {
            $holidayName = $lastSaturday['name'];
            $holidayType = 'WEEKLY_OFF';
            $paid = ($lastSaturday['isPaid'] ?? true) !== false;
            $autoStatus = 'WO';
        }

        if ($hasCheckIn) {
            return ['autoStatus' => null, 'holidayName' => $holidayName, 'paid' => $paid, 'holidayType' => $holidayType];
        }

        return ['autoStatus' => $autoStatus, 'holidayName' => $holidayName, 'paid' => $paid, 'holidayType' => $holidayType];
    }
}
