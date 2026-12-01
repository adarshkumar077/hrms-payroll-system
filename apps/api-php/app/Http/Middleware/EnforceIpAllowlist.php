<?php

namespace App\Http\Middleware;

use App\Services\Auth\BodyValidator;
use App\Services\Auth\SecurityPolicy;
use Closure;
use Illuminate\Http\Request;

/**
 * Port of Nest's IpAllowlistGuard. In the `auth.jwt` group it enforces the signed-in user's
 * company allowlist (`security.ip_allowlist`). On public routes (alias `ip.allowlist`, used by the
 * public auth routes) it checks the allowlist of `companyId` from the body when one is sent.
 * Uses $request->ip(), which honours Laravel's trusted proxies; X-Forwarded-For is never read
 * directly.
 */
class EnforceIpAllowlist
{
    public function handle(Request $request, Closure $next)
    {
        $ip = $request->ip();
        $user = $request->attributes->get('authUser');
        if ($user && $user->companyId) {
            SecurityPolicy::assertIpAllowed($ip, SecurityPolicy::ipAllowlist($user->companyId));
        } else {
            $companyId = BodyValidator::body($request)['companyId'] ?? null;
            if (is_string($companyId) && $companyId !== '') {
                SecurityPolicy::assertIpAllowed($ip, SecurityPolicy::ipAllowlist($companyId));
            }
        }

        return $next($request);
    }
}
