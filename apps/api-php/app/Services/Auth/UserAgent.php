<?php

namespace App\Services\Auth;

/** Port of apps/api/src/common/ua.util.ts (device/browser label for login_sessions). */
final class UserAgent
{
    /** @return array{device: string, browser: string} */
    public static function parse(?string $ua): array
    {
        if ($ua === null || $ua === '') {
            return ['device' => 'Unknown', 'browser' => 'Unknown'];
        }
        $device = 'Desktop';
        if (preg_match('/tablet|ipad/i', $ua)) {
            $device = 'Tablet';
        } elseif (preg_match('/mobile|android|iphone/i', $ua)) {
            $device = 'Mobile';
        }
        $browser = 'Unknown';
        if (preg_match('/edg\//i', $ua)) {
            $browser = 'Edge';
        } elseif (preg_match('/chrome/i', $ua)) {
            $browser = 'Chrome';
        } elseif (preg_match('/firefox/i', $ua)) {
            $browser = 'Firefox';
        } elseif (preg_match('/safari/i', $ua)) {
            $browser = 'Safari';
        }

        return ['device' => $device, 'browser' => $browser];
    }
}
