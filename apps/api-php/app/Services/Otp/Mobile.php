<?php

namespace App\Services\Otp;

/** Port of apps/api/src/auth/otp/mobile.util.ts (Indian mobile numbers for OTP login). */
final class Mobile
{
    /** The 10-digit national number, or null when the input is not a valid Indian mobile. */
    public static function normalizeIndian(mixed $input): ?string
    {
        if (! is_string($input)) {
            return null;
        }
        $digits = preg_replace('/[\s\-().]/u', '', $input);
        if (str_starts_with($digits, '+')) {
            $digits = substr($digits, 1);
        }
        if (! preg_match('/^\d+$/', $digits)) {
            return null;
        }
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return preg_match('/^[6-9]\d{9}$/', $digits) ? $digits : null;
    }

    /** For logs only: never log a full mobile number. */
    public static function mask(?string $national): string
    {
        if ($national === null || $national === '') {
            return '******';
        }

        return '******'.substr($national, -4);
    }

    /** Last 10 digits of a stored number, whatever format it was saved in. */
    public static function nationalDigits(?string $stored): ?string
    {
        if ($stored === null || $stored === '') {
            return null;
        }
        $d = preg_replace('/\D/', '', $stored);

        return strlen($d) >= 10 ? substr($d, -10) : null;
    }
}
