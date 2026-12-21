<?php

namespace App\Services\Attendance;

use Illuminate\Support\Facades\Storage;

/**
 * Object storage for selfies (port of the `local` driver of Node's StorageService). Files live on
 * Laravel's `local` disk under the same relative key Node uses (selfies/<company>/<yyyy-mm>/...);
 * they are served only through short-lived HMAC-signed API URLs (GET /storage/object).
 */
final class ObjectStorage
{
    public const SERVABLE = '#^selfies/[A-Za-z0-9_-]+/\d{4}-\d{2}/[A-Za-z0-9_-]+\.(jpg|png|webp)$#';

    private static function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk('local');
    }

    public static function cleanKey(string $key): string
    {
        $k = ltrim(str_replace('\\', '/', $key), '/');
        if ($k === '' || str_contains($k, '..')) {
            throw new \RuntimeException('Invalid storage key');
        }

        return $k;
    }

    public static function put(string $key, string $bytes): void
    {
        self::disk()->put(self::cleanKey($key), $bytes);
    }

    public static function exists(string $key): bool
    {
        return self::disk()->exists(self::cleanKey($key));
    }

    public static function get(string $key): ?string
    {
        $k = self::cleanKey($key);

        return self::disk()->exists($k) ? self::disk()->get($k) : null;
    }

    /** Delete a stored object; true when it existed. */
    public static function delete(string $key): bool
    {
        $k = self::cleanKey($key);
        if (! self::disk()->exists($k)) {
            return false;
        }

        return self::disk()->delete($k);
    }

    private static function secret(): string
    {
        $s = (string) (env('STORAGE_SIGNING_SECRET') ?: env('JWT_ACCESS_SECRET'));
        if ($s === '') {
            throw new \RuntimeException('STORAGE_SIGNING_SECRET (or JWT_ACCESS_SECRET) is required');
        }

        return 'storage-url:'.$s;
    }

    public static function sign(string $key, int $exp): string
    {
        return hash_hmac('sha256', $key."\n".$exp, self::secret());
    }

    public static function signedUrl(string $key, int $ttlSeconds = 300): string
    {
        $exp = time() + $ttlSeconds;
        $sig = self::sign($key, $exp);
        $base = rtrim((string) (env('API_PUBLIC_URL') ?: config('app.url')), '/');
        $prefix = trim((string) (env('API_PREFIX') ?: 'api/v1'), '/');

        return $base.'/'.$prefix.'/storage/object?key='.rawurlencode($key).'&exp='.$exp.'&sig='.$sig;
    }

    public static function verifySignature(string $key, int|float $exp, string $sig, ?int $nowMs = null): bool
    {
        $nowMs ??= (int) (microtime(true) * 1000);
        if (! is_finite((float) $exp) || $exp * 1000 < $nowMs) {
            return false;
        }

        return hash_equals(self::sign($key, (int) $exp), strtolower($sig));
    }
}
