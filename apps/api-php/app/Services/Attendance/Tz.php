<?php

namespace App\Services\Attendance;

use App\Exceptions\ApiException;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Date helpers shared by attendance and leave. DB timestamps are UTC; "date" columns are stored
 * as UTC midnight of the calendar date (Node's dateOnly()). Business-clock decisions (late
 * cut-off, weekly off, tenure) use Asia/Kolkata, the zone the Node server runs in.
 */
final class Tz
{
    public static function business(): string
    {
        try {
            return (string) config('app.business_timezone', 'Asia/Kolkata');
        } catch (\Throwable) {
            return 'Asia/Kolkata'; // plain unit tests without the app container
        }
    }

    public static function utc(DateTimeInterface $d): CarbonImmutable
    {
        return CarbonImmutable::instance($d)->utc();
    }

    /** Same instant expressed on the company (IST) clock. */
    public static function ist(DateTimeInterface $d): CarbonImmutable
    {
        return CarbonImmutable::instance($d)->setTimezone(self::business());
    }

    /** Node: new Date(Date.UTC(y, m, d)) of the UTC date of $d. */
    public static function dateOnly(DateTimeInterface $d): CarbonImmutable
    {
        $u = self::utc($d);

        return CarbonImmutable::create($u->year, $u->month, $u->day, 0, 0, 0, 'UTC');
    }

    /** Node: new Date(str). Date-only strings are UTC; zone-less date-times are company-local. */
    public static function parse(string $value): CarbonImmutable
    {
        $v = trim($value);
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                return CarbonImmutable::parse($v, 'UTC')->utc();
            }
            if (str_contains($v, 'T') && preg_match('/(Z|[+-]\d{2}(:?\d{2})?)$/i', $v)) {
                return CarbonImmutable::parse($v)->utc();
            }

            return CarbonImmutable::parse($v, self::business())->utc();
        } catch (\Throwable) {
            throw new ApiException(400, 'Invalid date');
        }
    }

    public static function dateKey(DateTimeInterface $d): string
    {
        return self::utc($d)->format('Y-m-d');
    }

    /** JS Date#toISOString */
    public static function iso(DateTimeInterface $d): string
    {
        return self::utc($d)->format('Y-m-d\TH:i:s.v\Z');
    }

    public static function daysInMonth(int $year, int $month): int
    {
        if ($month < 1 || $month > 12) {
            return 30;
        }

        return (int) CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'UTC')->daysInMonth;
    }
}
