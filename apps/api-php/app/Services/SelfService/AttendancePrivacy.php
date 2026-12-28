<?php

namespace App\Services\SelfService;

/**
 * Port of the relevant bits of apps/api/src/attendance/attendance-privacy.ts
 * (NOTE: the attendance module will own this; de-duplicate after merge).
 */
final class AttendancePrivacy
{
    private const GEO_RECORD_FIELDS = [
        'latitude', 'longitude', 'selfieUrl', 'checkInLatitude', 'checkInLongitude', 'checkInAddress',
        'checkInSelfieUrl', 'checkInMapsUrl', 'checkOutLatitude', 'checkOutLongitude', 'checkOutAddress',
        'checkOutSelfieUrl', 'checkOutMapsUrl',
    ];

    public static function checkOutLabel(?string $source): ?string
    {
        return match ($source) {
            'SYSTEM_LOGOUT' => 'Auto Checkout',
            'MANUAL_OUT' => 'Manual OUT',
            'HR_MANUAL' => 'Manual (HR)',
            default => null,
        };
    }

    /** @param array<string,mixed> $rec camelCase record (toApi shape) */
    public static function sanitize(array $rec, bool $privileged = false): array
    {
        $rec['checkOutLabel'] = self::checkOutLabel(is_string($rec['checkOutSource'] ?? null) ? $rec['checkOutSource'] : null);
        if ($privileged) {
            return $rec;
        }
        foreach (self::GEO_RECORD_FIELDS as $f) {
            unset($rec[$f]);
        }
        unset($rec['sourceNote']);

        return $rec;
    }
}
