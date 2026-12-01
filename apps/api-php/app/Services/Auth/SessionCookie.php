<?php

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Port of apps/api/src/auth/session-cookie.ts (browser session transport).
 *
 * - Web (`X-Client: web`): refresh token only in the httpOnly cookie `eitf_rt` scoped to
 *   /<API_PREFIX>/auth, never in the JSON body.
 * - Mobile / API: `refreshToken` in the body, no cookie.
 * - A refresh/logout that uses the cookie must carry `X-CSRF: 1`.
 *
 * The api middleware group has no EncryptCookies, so the cookie value is the raw token, as in Node.
 */
final class SessionCookie
{
    public const REFRESH_COOKIE = 'eitf_rt';

    public static function refreshTtlDays(): int
    {
        $raw = (string) (config('auth.eitf.jwt_refresh_ttl') ?: '7d');
        if (str_ends_with($raw, 'd')) {
            $n = substr($raw, 0, -1);
            if (is_numeric($n) && (float) $n > 0) {
                return (int) $n;
            }
        }

        return 7;
    }

    public static function path(): string
    {
        $prefix = trim((string) (config('auth.eitf.api_prefix') ?: 'api/v1'), '/');

        return "/{$prefix}/auth";
    }

    /** Secure by default; COOKIE_SECURE=false only for plain-http local dev. */
    public static function secure(): bool
    {
        $v = config('auth.eitf.cookie_secure', 'true');
        if (is_bool($v)) {
            return $v;
        }

        return strtolower((string) ($v ?? 'true')) !== 'false';
    }

    public static function isWebClient(Request $request): bool
    {
        return strtolower(trim((string) $request->header('X-Client', ''))) === 'web';
    }

    public static function hasCsrfHeader(Request $request): bool
    {
        return trim((string) $request->header('X-CSRF', '')) === '1';
    }

    public static function assertCsrfHeader(Request $request): void
    {
        if (! self::hasCsrfHeader($request)) {
            throw new ApiException(403, 'Missing X-CSRF header.', 'CSRF_HEADER_REQUIRED');
        }
    }

    /**
     * Body wins (mobile); otherwise the httpOnly cookie (web).
     *
     * @return array{0: ?string, 1: 'body'|'cookie'|null}
     */
    public static function readRefreshToken(Request $request, mixed $bodyToken): array
    {
        $fromBody = is_string($bodyToken) ? trim($bodyToken) : '';
        if ($fromBody !== '') {
            return [$fromBody, 'body'];
        }
        $fromCookie = $request->cookies->get(self::REFRESH_COOKIE);
        if (is_string($fromCookie) && $fromCookie !== '') {
            return [$fromCookie, 'cookie'];
        }

        return [null, null];
    }

    public static function makeCookie(string $token): Cookie
    {
        return new Cookie(
            self::REFRESH_COOKIE,
            $token,
            time() + self::refreshTtlDays() * 86400,
            self::path(),
            null,
            self::secure(),
            true,
            false,
            Cookie::SAMESITE_STRICT,
        );
    }

    public static function clearCookie(): Cookie
    {
        // Same attributes as the set cookie (Express clearCookie), expired in 1970.
        return new Cookie(self::REFRESH_COOKIE, '', 1, self::path(), null, self::secure(), true, false, Cookie::SAMESITE_STRICT);
    }

    /**
     * Shapes a session response. Web gets the refresh token as a cookie and a body without
     * `refreshToken`; everyone else gets the body unchanged.
     *
     * @param  array<string, mixed>  $session
     */
    public static function deliver(Request $request, array $session, int $status, bool $forceWeb = false): JsonResponse
    {
        if (! $forceWeb && ! self::isWebClient($request)) {
            return new JsonResponse($session, $status);
        }
        $token = (string) $session['refreshToken'];
        unset($session['refreshToken']);
        $response = new JsonResponse($session, $status);
        $response->headers->setCookie(self::makeCookie($token));

        return $response;
    }
}
