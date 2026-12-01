<?php

namespace App\Support;

/**
 * cuid (v1) compatible id generator: 'c' + timestamp + counter + fingerprint + random (25 chars).
 * Prisma generates ids client-side (@default(cuid())), so the DB has no default; Eloquent
 * models must supply one (see Models\Concerns\HasCuid).
 */
final class Cuid
{
    private static int $counter = 0;

    public static function generate(): string
    {
        $ts = base_convert((string) (int) (microtime(true) * 1000), 10, 36);
        self::$counter = (self::$counter + 1) % 1679616; // 36^4
        $count = str_pad(base_convert((string) self::$counter, 10, 36), 4, '0', STR_PAD_LEFT);
        $fp = str_pad(substr(base_convert((string) getmypid(), 10, 36), -2), 2, '0', STR_PAD_LEFT)
            .str_pad(substr(base_convert((string) crc32(gethostname() ?: 'h'), 10, 36), -2), 2, '0', STR_PAD_LEFT);
        $rand = '';
        for ($i = 0; $i < 2; $i++) {
            $rand .= str_pad(base_convert((string) random_int(0, 1679615), 10, 36), 4, '0', STR_PAD_LEFT);
        }

        return 'c'.$ts.$count.$fp.$rand;
    }
}
