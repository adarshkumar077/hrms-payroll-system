<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Services\Auth\AccessToken;
use App\Support\AuthUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `auth.jwt`: mirrors Nest's JwtStrategy. Bearer token → active user (ACTIVE or
 * PENDING_PASSWORD_CHANGE) with roles and module access → $request->attributes['authUser'].
 *
 * The auth agent (B1) adds the remaining global guards as separate middleware
 * (password-change, IP allowlist, 2FA) and appends them to the `auth.jwt` group.
 */
class JwtAuthenticate
{
    public function handle(Request $request, Closure $next)
    {
        $header = (string) $request->header('Authorization', '');
        if (! str_starts_with($header, 'Bearer ')) {
            throw new ApiException(401, 'Unauthorized');
        }
        $claims = AccessToken::decode(substr($header, 7));
        if (! $claims) {
            throw new ApiException(401, 'Unauthorized');
        }

        $user = DB::table('users')
            ->where('id', $claims['sub'])
            ->where('company_id', $claims['companyId'])
            ->whereIn('status', ['ACTIVE', 'PENDING_PASSWORD_CHANGE'])
            ->first();
        if (! $user) {
            throw new ApiException(401, 'Unauthorized');
        }

        $roles = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $user->id)
            ->pluck('roles.code')->map(fn ($c) => (string) $c)->values()->all();
        $modules = DB::table('user_module_access')
            ->where('user_id', $user->id)->where('can_access', true)
            ->pluck('module_key')->all();

        $request->attributes->set('authUser', new AuthUser(
            id: $user->id,
            companyId: $user->company_id,
            email: $user->email,
            mobile: $user->mobile,
            displayName: $user->display_name,
            roles: $roles,
            employeeId: $user->employee_id,
            moduleAccess: $modules,
            forcePasswordChange: (bool) $user->force_password_change,
            status: (string) $user->status,
        ));

        return $next($request);
    }
}
