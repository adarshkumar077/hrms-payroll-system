<?php

namespace App\Services\Reports;

use App\Models\Company;
use App\Services\Attendance\AttendanceFormat;
use App\Services\Attendance\Tz;
use Carbon\CarbonImmutable;

/** Display helpers shared by the monthly workbook, attendance reports and the dashboard. */
final class ReportFormat
{
    public const DASH = '—';

    public const MONTHS = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September',
        'October', 'November', 'December'];

    public static function companyName(string $companyId): string
    {
        $c = Company::find($companyId);

        return ($c?->legal_name ?: $c?->name) ?: 'Company';
    }

    public static function monthLabel(int $year, int $month): string
    {
        return self::MONTHS[$month].' '.$year;
    }

    /** "10:31 am" (IST) from the ledger's ISO timestamp; null when absent. */
    public static function time(?string $iso): ?string
    {
        return $iso ? AttendanceFormat::formatTime(CarbonImmutable::parse($iso)) : null;
    }

    /** "8h 32m"; null when unknown. */
    public static function minutes(int|float|null $m): ?string
    {
        return $m === null ? null : AttendanceFormat::formatMinutes($m);
    }

    public static function generatedAt(): string
    {
        return Tz::ist(CarbonImmutable::now('UTC'))->format('d M Y, h:i A').' IST';
    }

    /** Human label for a ledger day (counted or not). */
    public static function dayStatusLabel(array $day): string
    {
        if ($day['counted']) {
            return (string) $day['statusLabel'];
        }

        return match ($day['source']) {
            'before_joining' => 'Before joining',
            'after_exit' => 'After exit',
            default => 'Not yet ('.($day['expectedStatus'] ? (\App\Services\Ledger\MonthLedger::STATUS_LABELS[$day['expectedStatus']] ?? $day['expectedStatus']) : 'working day').')',
        };
    }

    /** "Diwali (Paid)", "Weekly Off (Unpaid)" for days off; holiday name otherwise; null when none. */
    public static function dayOffLabel(array $day): ?string
    {
        $status = $day['status'] ?? $day['expectedStatus'] ?? null;
        if (in_array($status, ['WO', 'PH', 'H'], true)) {
            $name = $day['holidayName'] ?: ($status === 'WO' ? 'Weekly Off' : 'Holiday');
            $paid = $day['paid'] ?? null;

            return $paid === null ? $name : $name.' ('.($paid ? 'Paid' : 'Unpaid').')';
        }

        return $day['holidayName'] ?: null;
    }

    /** "Y (#3 → Half Day)" / "Y (#1)" / null */
    public static function lateLabel(array $day): ?string
    {
        if (! $day['isLate'] || $day['lateNo'] === null) {
            return null;
        }

        return 'Y (#'.$day['lateNo'].($day['lateConverted'] ? ' → Half Day' : '').')';
    }

    /** Check-out cell: time, "missing checkout" flags. */
    public static function outLabel(array $day, string $today): ?string
    {
        $t = self::time($day['checkOutAt']);
        if ($day['missingCheckout']) {
            return ($t ? $t.' ' : '').'(auto 9 PM, missing checkout)';
        }
        if ($day['open']) {
            return $day['date'] < $today ? 'Missing checkout' : 'Still checked in';
        }

        return $t;
    }

    public static function isMissingCheckout(array $day, string $today): bool
    {
        return $day['missingCheckout'] || ($day['open'] && $day['date'] < $today);
    }
}
