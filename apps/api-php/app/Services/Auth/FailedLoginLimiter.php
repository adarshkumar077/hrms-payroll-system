<?php

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Port of apps/api/src/auth/failed-login-limiter.ts: per-IP limit on FAILED password logins
 * (default AUTH_FAILED_LOGIN_LIMIT=10 within 10 minutes). Successful logins are never counted.
 *
 * Node keeps the list in process memory; PHP has no long-lived process, so the timestamps live in
 * the Laravel cache (file store on shared hosting), keyed by IP.
 */
final class FailedLoginLimiter
{
    public readonly int $limit;

    private Repository $cache;

    private Closure $now;

    public function __construct(?int $limit = null, public readonly int $windowMs = 600_000, ?Closure $now = null, ?Repository $cache = null)
    {
        $configured = (int) config('auth.eitf.failed_login_limit', 10);
        $this->limit = $limit ?? ($configured > 0 ? $configured : 10);
        $this->now = $now ?? fn (): int => (int) (microtime(true) * 1000);
        $this->cache = $cache ?? Cache::store();
    }

    private function key(string $ip): string
    {
        return 'auth:failed-login:'.sha1($ip);
    }

    /** @return int[] */
    private function recent(string $ip): array
    {
        $cutoff = ($this->now)() - $this->windowMs;
        $list = array_values(array_filter((array) $this->cache->get($this->key($ip), []), fn ($t) => $t > $cutoff));

        return $list;
    }

    /** Throws 429 when this IP has too many recent failures. */
    public function assertAllowed(string $ip): void
    {
        if (count($this->recent($ip)) >= $this->limit) {
            throw new ApiException(429, 'Too many failed sign-in attempts from this network. Try again in a few minutes.');
        }
    }

    public function recordFailure(string $ip): void
    {
        $list = $this->recent($ip);
        $list[] = ($this->now)();
        $this->cache->put($this->key($ip), $list, (int) ceil($this->windowMs / 1000));
    }
}
