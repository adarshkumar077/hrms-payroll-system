<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;

/**
 * Port of Nest's PasswordChangeGuard (runs right after JwtAuthenticate in the `auth.jwt` group).
 * A user with force_password_change gets 403 PASSWORD_CHANGE_REQUIRED on every route except
 * those marked "allow during password change" (Nest @AllowDuringPasswordChange): mark a route with
 *   EnforcePasswordChange::allow(Route::post(...));
 * The flag is re-read from the DB on every request by JwtAuthenticate, so the block lifts as soon
 * as the password is changed (no new token needed).
 */
class EnforcePasswordChange
{
    public const ACTION_KEY = 'allowDuringPasswordChange';

    public const CODE = 'PASSWORD_CHANGE_REQUIRED';

    /** Marks a route as reachable while a password change is pending. */
    public static function allow(\Illuminate\Routing\Route $route): \Illuminate\Routing\Route
    {
        return $route->setAction(array_merge($route->getAction(), [self::ACTION_KEY => true]));
    }

    public function handle(Request $request, Closure $next)
    {
        $user = $request->attributes->get('authUser');
        if ($user && $user->forcePasswordChange && ! ($request->route()?->getAction(self::ACTION_KEY) ?? false)) {
            throw new ApiException(403, 'You must change your password before continuing.', self::CODE);
        }

        return $next($request);
    }
}
