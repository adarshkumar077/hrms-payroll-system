<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;

/**
 * `auth.throttle:<limit>,<name>` — per-IP, per-route limit per minute, like Nest's
 * @Throttle({ default: { limit, ttl: 60_000 } }) on the public auth routes. 429 body message is
 * Nest's "ThrottlerException: Too Many Requests".
 *
 * (Laravel's own `throttle` middleware calls $request->user(), which needs a Laravel auth guard;
 * this API is stateless JWT, so the auth routes use this IP-keyed limiter instead.)
 */
class ThrottleAuthRoute
{
    public function __construct(private readonly RateLimiter $limiter) {}

    public function handle(Request $request, Closure $next, string $limit, string $name = 'auth')
    {
        $key = 'throttle:'.$name.':'.sha1((string) $request->ip());
        if ($this->limiter->tooManyAttempts($key, max(1, (int) $limit))) {
            throw new ApiException(429, 'ThrottlerException: Too Many Requests');
        }
        $this->limiter->hit($key, 60);

        return $next($request);
    }
}
