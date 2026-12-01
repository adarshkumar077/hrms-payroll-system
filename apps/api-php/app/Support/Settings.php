<?php

namespace App\Support;

use App\Support\Cuid;
use Illuminate\Support\Facades\DB;

/**
 * company_settings access (JSON `value` per key), mirroring SecurityService.getSetting* in Node.
 * Shared by every module: read settings only through this class.
 */
final class Settings
{
    /** Raw decoded JSON value, or $fallback when the row is missing. */
    public static function get(string $companyId, string $key, mixed $fallback = null): mixed
    {
        $row = DB::table('company_settings')->where('company_id', $companyId)->where('key', $key)->value('value');

        return $row === null ? $fallback : json_decode($row, true);
    }

    /** Node: Boolean(row.value). */
    public static function bool(string $companyId, string $key, bool $fallback): bool
    {
        $row = DB::table('company_settings')->where('company_id', $companyId)->where('key', $key)->value('value');
        if ($row === null) {
            return $fallback;
        }
        $v = json_decode($row, true);

        return ! ($v === false || $v === null || $v === 0 || $v === 0.0 || $v === '');
    }

    /** Node: Number(row.value), fallback when not finite. */
    public static function number(string $companyId, string $key, float|int $fallback): float|int
    {
        $v = self::get($companyId, $key);
        if ($v === null || is_array($v) || is_bool($v)) {
            return $v === true ? 1 : ($v === false ? 0 : $fallback);
        }
        if (is_string($v) && trim($v) === '') {
            return 0;
        }

        return is_numeric($v) ? $v + 0 : $fallback;
    }

    /** Upsert a setting (value stored as JSON). */
    public static function put(string $companyId, string $key, mixed $value, ?string $updatedBy = null, string $group = 'general'): void
    {
        $now = now('UTC');
        $json = json_encode($value);
        $updated = DB::table('company_settings')->where('company_id', $companyId)->where('key', $key)
            ->update(['value' => $json, 'updated_by' => $updatedBy, 'updated_at' => $now]);
        if (! $updated) {
            DB::table('company_settings')->insert([
                'id' => Cuid::generate(), 'company_id' => $companyId, 'key' => $key, 'value' => $json,
                'group' => $group, 'updated_by' => $updatedBy, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
}
