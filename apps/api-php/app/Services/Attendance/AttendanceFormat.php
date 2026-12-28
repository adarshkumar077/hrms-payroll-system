<?php

namespace App\Services\Attendance;

use DateTimeInterface;

/** Port of attendance-format.ts. */
final class AttendanceFormat
{
    /** "8h 32m" */
    public static function formatMinutes(int|float|null $m): string
    {
        if ($m === null || is_nan((float) $m)) {
            return '—';
        }
        $total = max(0, (int) self::jsRound($m));

        return intdiv($total, 60).'h '.($total % 60).'m';
    }

    /** "08:58" */
    public static function formatHoursClock(int|float|null $m): string
    {
        if ($m === null || is_nan((float) $m)) {
            return '—';
        }
        $total = max(0, (int) self::jsRound($m));

        return sprintf('%02d:%02d', intdiv($total, 60), $total % 60);
    }

    public static function workMinutesBetween(?DateTimeInterface $in, ?DateTimeInterface $out, int|float|null $stored): ?int
    {
        if ($stored !== null) {
            return max(0, (int) self::jsRound($stored));
        }
        if (! $in || ! $out) {
            return null;
        }

        return max(0, (int) self::jsRound(($out->getTimestamp() - $in->getTimestamp()) / 60));
    }

    /** "10:31 am" in Asia/Kolkata */
    public static function formatTime(?DateTimeInterface $d): string
    {
        if (! $d) {
            return '—';
        }

        return strtolower(Tz::ist($d)->format('g:i a'));
    }

    public static function shortLocation(?string $address, int|float|null $lat = null, int|float|null $lng = null): string
    {
        if ($address !== null && trim($address) !== '') {
            $parts = array_values(array_filter(array_map('trim', explode(',', $address)), fn ($p) => $p !== ''));
            if (count($parts) === 0) {
                return '—';
            }
            if (count($parts) === 1) {
                return $parts[0];
            }

            return $parts[0].', '.$parts[1];
        }
        if ($lat !== null && $lng !== null && is_finite((float) $lat) && is_finite((float) $lng)) {
            return number_format((float) $lat, 5, '.', '').', '.number_format((float) $lng, 5, '.', '');
        }

        return '—';
    }

    public static function buildMapsUrl(float|int $lat, float|int $lng): string
    {
        return 'https://www.google.com/maps?q='.self::jsNum($lat).','.self::jsNum($lng);
    }

    /** JS Math.round: half rounds toward +infinity. */
    public static function jsRound(int|float $v): float
    {
        return floor($v + 0.5);
    }

    /** Number -> string like JS template literals (19.0 -> "19"). */
    public static function jsNum(int|float $v): string
    {
        if (is_float($v) && floor($v) == $v && abs($v) < 1e15) {
            return (string) (int) $v;
        }

        return (string) json_encode($v);
    }
}
