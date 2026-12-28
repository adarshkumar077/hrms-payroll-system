<?php

namespace App\Services\Attendance;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/** Port of attendance-privacy.ts: photo/GPS visibility and the 9:00 PM Asia/Kolkata auto-checkout. */
final class AttendancePrivacy
{
    public const MANUAL_OUT = 'MANUAL_OUT';

    public const SYSTEM_LOGOUT = 'SYSTEM_LOGOUT';

    public const HR_MANUAL = 'HR_MANUAL';

    private const GEO_RECORD_FIELDS = [
        'latitude', 'longitude', 'selfieUrl', 'checkInLatitude', 'checkInLongitude', 'checkInAddress',
        'checkInSelfieUrl', 'checkInMapsUrl', 'checkOutLatitude', 'checkOutLongitude', 'checkOutAddress',
        'checkOutSelfieUrl', 'checkOutMapsUrl',
    ];

    private const GEO_PUNCH_FIELDS = ['latitude', 'longitude', 'accuracyM', 'address', 'mapsUrl', 'selfieUrl'];

    public static function checkOutSourceLabel(?string $source): ?string
    {
        return match ($source) {
            self::SYSTEM_LOGOUT => 'Auto Checkout',
            self::MANUAL_OUT => 'Manual OUT',
            self::HR_MANUAL => 'Manual (HR)',
            default => null,
        };
    }

    public static function dateKeyInTz(DateTimeInterface $d): string
    {
        return Tz::ist($d)->format('Y-m-d');
    }

    /** 21:00 Asia/Kolkata on the date key (= 15:30 UTC). */
    public static function autoCheckoutUtcForDateKey(string $dateKey): CarbonImmutable
    {
        return CarbonImmutable::parse($dateKey.'T15:30:00.000Z')->utc();
    }

    public static function nextSystemLogoutAt(DateTimeInterface $checkInAt): CarbonImmutable
    {
        $key = self::dateKeyInTz($checkInAt);
        $ninePm = self::autoCheckoutUtcForDateKey($key);
        if ($checkInAt->getTimestamp() < $ninePm->getTimestamp()) {
            return $ninePm;
        }
        $next = CarbonImmutable::parse($key, 'UTC')->addDay();

        return self::autoCheckoutUtcForDateKey($next->format('Y-m-d'));
    }

    public static function isDueForSystemLogout(DateTimeInterface $checkInAt, DateTimeInterface $now): bool
    {
        return $now->getTimestamp() >= self::nextSystemLogoutAt($checkInAt)->getTimestamp();
    }

    public static function sanitizePunch(array $punch): array
    {
        return array_diff_key($punch, array_flip(self::GEO_PUNCH_FIELDS));
    }

    /** @param array<string,mixed> $rec camelCase record */
    public static function sanitizeAttendanceRecord(array $rec, bool $privileged): array
    {
        $rec['checkOutLabel'] = self::checkOutSourceLabel(is_string($rec['checkOutSource'] ?? null) ? $rec['checkOutSource'] : null);
        if ($privileged) {
            return $rec;
        }
        $stripped = array_diff_key($rec, array_flip(self::GEO_RECORD_FIELDS));
        unset($stripped['sourceNote']);
        if (isset($stripped['punches']) && is_array($stripped['punches'])) {
            $stripped['punches'] = array_map(fn ($p) => is_array($p) ? self::sanitizePunch($p) : $p, $stripped['punches']);
        }
        if (isset($stripped['auditLogs']) && is_array($stripped['auditLogs'])) {
            $stripped['auditLogs'] = array_map(
                fn ($a) => is_array($a) ? array_merge($a, ['beforeJson' => null, 'afterJson' => null]) : $a,
                $stripped['auditLogs'],
            );
        }

        return $stripped;
    }

    public static function sanitizeAttendanceRecords(array $records, bool $privileged): array
    {
        return array_map(fn ($r) => self::sanitizeAttendanceRecord($r, $privileged), $records);
    }
}
