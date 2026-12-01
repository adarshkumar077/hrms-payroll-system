<?php

namespace App\Services\Attendance;

use App\Exceptions\ApiException;
use DateTimeInterface;

/** Port of selfie-storage.ts (data-URL validation, storage keys, signed-URL mapping). */
final class SelfieStorage
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    public const KEY_PREFIX = 'storage:';

    public const URL_TTL_SECONDS = 300;

    private const DATA_URL_RE = '#^data:(image/[a-z0-9.+-]+);base64,([A-Za-z0-9+/=\s]+)$#i';

    private const EXT = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public static function isDataImageUrl(mixed $v): bool
    {
        return is_string($v) && str_starts_with($v, 'data:image');
    }

    public static function isStorageRef(mixed $v): bool
    {
        return is_string($v) && str_starts_with($v, self::KEY_PREFIX);
    }

    public static function keyFromRef(string $ref): string
    {
        return substr($ref, strlen(self::KEY_PREFIX));
    }

    /** Detect type from magic bytes (jpeg / png / webp only). */
    public static function detectImageMime(string $buf): ?string
    {
        $n = strlen($buf);
        if ($n >= 3 && ord($buf[0]) === 0xFF && ord($buf[1]) === 0xD8 && ord($buf[2]) === 0xFF) {
            return 'image/jpeg';
        }
        if ($n >= 8 && ord($buf[0]) === 0x89 && ord($buf[1]) === 0x50 && ord($buf[2]) === 0x4E && ord($buf[3]) === 0x47) {
            return 'image/png';
        }
        if ($n >= 12 && substr($buf, 0, 4) === 'RIFF' && substr($buf, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return null;
    }

    /** @return array{buffer:string,mime:string} */
    public static function decodeDataUrl(string $dataUrl): array
    {
        if (! preg_match(self::DATA_URL_RE, trim($dataUrl), $m)) {
            throw new ApiException(400, 'Selfie must be a base64 image data URL');
        }
        if (strlen($m[2]) > (int) ceil((self::MAX_BYTES * 4) / 3) + 16) {
            throw new ApiException(400, 'Selfie image is too large (max 2 MB)');
        }
        $buffer = base64_decode(preg_replace('/\s+/', '', $m[2]), false);
        if ($buffer === false || $buffer === '') {
            throw new ApiException(400, 'Selfie image is empty');
        }
        if (strlen($buffer) > self::MAX_BYTES) {
            throw new ApiException(400, 'Selfie image is too large (max 2 MB)');
        }
        $mime = self::detectImageMime($buffer);
        if (! $mime) {
            throw new ApiException(400, 'Selfie must be a JPEG, PNG or WebP image');
        }

        return ['buffer' => $buffer, 'mime' => $mime];
    }

    /** selfies/<companyId>/<yyyy-mm>/<recordId>-<in|out>-<random>.<ext> */
    public static function buildKey(string $companyId, string $recordId, string $punchType, DateTimeInterface $at, string $mime = 'image/jpeg'): string
    {
        $u = Tz::utc($at);
        $dir = $punchType === 'IN' ? 'in' : 'out';

        return sprintf('selfies/%s/%s/%s-%s-%s.%s', $companyId, $u->format('Y-m'), $recordId, $dir, bin2hex(random_bytes(8)), self::EXT[$mime] ?? 'jpg');
    }

    /**
     * Replace `storage:<key>` values on an (already privacy-sanitised) record / punches with
     * signed URLs. `data:` and other values pass through; absent fields stay absent.
     *
     * @param  callable(string):string  $sign
     */
    public static function mapUrls(?array $record, callable $sign): ?array
    {
        if ($record === null) {
            return null;
        }
        foreach (['selfieUrl', 'checkInSelfieUrl', 'checkOutSelfieUrl'] as $f) {
            if (isset($record[$f]) && self::isStorageRef($record[$f])) {
                $record[$f] = $sign(self::keyFromRef($record[$f]));
            }
        }
        if (isset($record['punches']) && is_array($record['punches'])) {
            $record['punches'] = array_map(fn ($p) => is_array($p) ? self::mapUrls($p, $sign) : $p, $record['punches']);
        }

        return $record;
    }
}
