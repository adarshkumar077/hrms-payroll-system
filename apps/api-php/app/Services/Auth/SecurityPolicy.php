<?php

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use App\Support\Settings;

/**
 * The parts of apps/api/src/security/security.service.ts the auth flow and the global guards
 * need: company password policy, IP allowlist. (The /security HTTP module is a separate port.)
 */
final class SecurityPolicy
{
    /** SecurityService.validatePassword: 400 with the first rule that fails. */
    public static function validatePassword(string $companyId, string $password): void
    {
        $minLen = Settings::number($companyId, 'security.password_min_length', 10);
        $needUpper = Settings::bool($companyId, 'security.password_require_upper', true);
        $needNum = Settings::bool($companyId, 'security.password_require_number', true);
        $needSpecial = Settings::bool($companyId, 'security.password_require_special', false);
        // JS string length counts UTF-16 code units.
        if (strlen(mb_convert_encoding($password, 'UTF-16LE', 'UTF-8')) / 2 < $minLen) {
            throw new ApiException(400, 'Password must be at least '.self::num($minLen).' characters');
        }
        if ($needUpper && ! preg_match('/[A-Z]/', $password)) {
            throw new ApiException(400, 'Password must include an uppercase letter');
        }
        if ($needNum && ! preg_match('/[0-9]/', $password)) {
            throw new ApiException(400, 'Password must include a number');
        }
        if ($needSpecial && ! preg_match('/[^A-Za-z0-9]/', $password)) {
            throw new ApiException(400, 'Password must include a special character');
        }
    }

    /** @return string[] SecurityService.getIpAllowlist */
    public static function ipAllowlist(string $companyId): array
    {
        $v = Settings::get($companyId, 'security.ip_allowlist');
        if ($v === null) {
            return [];
        }
        if (is_array($v)) {
            return array_map(fn ($x) => is_scalar($x) || $x === null ? self::jsString($x) : json_encode($x), array_values($v));
        }
        if (is_string($v)) {
            $parsed = json_decode($v, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return is_array($parsed) && array_is_list($parsed) ? array_map(fn ($x) => self::jsString($x), $parsed) : [];
            }

            return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $v) ?: []), fn ($s) => $s !== ''));
        }

        return [];
    }

    /** SecurityService.assertIpAllowed: 403 when the list is non-empty and the IP is not on it. */
    public static function assertIpAllowed(?string $clientIp, array $allowlist): void
    {
        if (! $allowlist) {
            return;
        }
        $ip = preg_replace('/^::ffff:/', '', (string) ($clientIp ?? ''));
        if ($ip === '' || $ip === '::1' || $ip === '127.0.0.1') {
            return; // always allow localhost for admin/dev
        }
        foreach ($allowlist as $entry) {
            $e = trim((string) $entry);
            if ($e === '') {
                continue;
            }
            if (str_ends_with($e, '*') ? str_starts_with($ip, substr($e, 0, -1)) : $e === $ip) {
                return;
            }
        }
        throw new ApiException(403, "IP {$ip} is not on the allow-list");
    }

    private static function jsString(mixed $x): string
    {
        return match (true) {
            $x === null => 'null',
            $x === true => 'true',
            $x === false => 'false',
            default => (string) $x,
        };
    }

    private static function num(float|int $n): string
    {
        return is_float($n) && floor($n) == $n ? (string) (int) $n : (string) $n;
    }
}
