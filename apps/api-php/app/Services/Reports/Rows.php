<?php

namespace App\Services\Reports;

use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Helpers for shaping query-builder rows (tables without an Eloquent model yet) into Prisma-style
 * JSON: camelCase keys, ISO-UTC dates, money as 2dp numbers, float columns as floats.
 * NOTE: duplicates what the per-module Eloquent models' toApi() does for modelled tables.
 */
final class Rows
{
    public static function name(object|array $e): string
    {
        $e = (array) $e;

        return trim(($e['first_name'] ?? '').' '.($e['last_name'] ?? ''));
    }

    public static function iso(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }

        return CarbonImmutable::parse((string) $v, 'UTC')->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    /** First 10 chars (YYYY-MM-DD) of a DATE/TIMESTAMP value, '' when null (Node: toISOString().slice(0,10)). */
    public static function day(mixed $v): string
    {
        return $v === null ? '' : substr((string) $v, 0, 10);
    }

    /**
     * @param  string[]  $money  DECIMAL columns (snake_case) -> number
     * @param  string[]  $floats  FLOAT columns -> float
     * @param  string[]  $json  JSON(B) columns -> decoded
     * @param  string[]  $dates  columns to ISO-8601 (any column named *_at is converted automatically)
     * @return array<string,mixed>
     */
    public static function camel(object|array $row, array $money = [], array $floats = [], array $json = [], array $dates = []): array
    {
        $out = [];
        foreach ((array) $row as $k => $v) {
            if ($v !== null) {
                if (in_array($k, $money, true)) {
                    $v = Money::toNumber($v);
                } elseif (in_array($k, $floats, true)) {
                    $v = (float) $v;
                } elseif (in_array($k, $json, true)) {
                    $v = is_string($v) ? json_decode($v, true) : $v;
                } elseif (in_array($k, $dates, true) || str_ends_with($k, '_at')) {
                    $v = self::iso($v);
                }
            }
            $out[Str::camel($k)] = $v;
        }

        return $out;
    }
}
