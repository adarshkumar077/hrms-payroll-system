<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Support\Settings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Port of Nest's Require2faGuard: when `security.require_2fa_for_admins` is on, SUPER_ADMIN / HR /
 * ADMIN users without TOTP get 403 on every authenticated route except /auth/2fa*, /auth/me,
 * /auth/logout and /auth/password* (matched as URL substrings, as in Node).
 */
class Require2fa
{
    public const MESSAGE = '2FA is required for Super Admin/HR. Complete setup via POST /auth/2fa/setup and /auth/2fa/confirm.';

    public function handle(Request $request, Closure $next)
    {
        $user = $request->attributes->get('authUser');
        if (! $user || ! $user->companyId) {
            return $next($request);
        }
        $url = $request->getRequestUri();
        foreach (['/auth/2fa', '/auth/me', '/auth/logout', '/auth/password'] as $exempt) {
            if (str_contains($url, $exempt)) {
                return $next($request);
            }
        }
        if (! array_intersect($user->roles, ['SUPER_ADMIN', 'HR', 'ADMIN'])) {
            return $next($request);
        }
        if (! Settings::bool($user->companyId, 'security.require_2fa_for_admins', false)) {
            return $next($request);
        }
        $enabled = DB::table('users')->where('id', $user->id)->where('company_id', $user->companyId)->value('totp_enabled');
        if (! $enabled) {
            throw new ApiException(403, self::MESSAGE);
        }

        return $next($request);
    }
}
