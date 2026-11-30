<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Support\AuthUser;
use Closure;
use Illuminate\Http\Request;

/**
 * `roles:HR,ADMIN,SUPER_ADMIN`: mirrors Nest's @Roles + RolesGuard. The user needs any one of
 * the listed roles. There is no implicit SUPER_ADMIN bypass: list it like Nest does.
 */
class RequireRoles
{
    public function handle(Request $request, Closure $next, string ...$roles)
    {
        $user = AuthUser::of($request);
        if ($roles && ! $user->hasRole(...$roles)) {
            throw new ApiException(403, 'Forbidden resource');
        }

        return $next($request);
    }
}
