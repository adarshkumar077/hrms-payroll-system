<?php

namespace App\Services\Payroll;

use Brick\Math\BigDecimal;

/**
 * JavaScript value semantics needed to port the Node payroll code faithfully over loosely-typed
 * JSON (config_json, company_settings values): truthiness, Number(), and a safe Money input.
 */
final class Js
{
    /** JS truthiness (`!!v`). */
    public static function truthy(mixed $v): bool
    {
        if (is_array($v) || is_object($v)) {
            return true;
        }
        if (is_float($v) && is_nan($v)) {
            return false;
        }

        return ! ($v === null || $v === false || $v === 0 || $v === 0.0 || $v === '');
    }

    /** JS `typeof v === 'number'` (and finite, which JSON guarantees). */
    public static function isNumber(mixed $v): bool
    {
        return is_int($v) || is_float($v);
    }

    /** JS Number(v); NaN is returned as NAN. */
    public static function number(mixed $v): float|int
    {
        if ($v === null || $v === false) {
            return 0;
        }
        if ($v === true) {
            return 1;
        }
        if (is_int($v) || is_float($v)) {
            return $v;
        }
        if ($v instanceof BigDecimal) {
            return $v->toFloat();
        }
        if (is_string($v)) {
            $s = trim($v);
            if ($s === '') {
                return 0;
            }
            if (preg_match('/^[+-]?(\d+\.?\d*|\.\d+)(e[+-]?\d+)?$/i', $s)) {
                return $s + 0;
            }
            if (preg_match('/^0x[0-9a-f]+$/i', $s)) {
                return hexdec($s);
            }
            if (preg_match('/^[+-]?Infinity$/', $s)) {
                return str_starts_with($s, '-') ? -INF : INF;
            }

            return NAN;
        }
        if (is_array($v)) {
            if ($v === []) {
                return 0;
            }
            if (array_is_list($v) && count($v) === 1) {
                return self::number(is_array($v[0]) ? (string) json_encode($v[0]) : $v[0]);
            }
        }

        return NAN;
    }

    /** `Number(v) || 0` */
    public static function numberOr0(mixed $v): float|int
    {
        $n = self::number($v);

        return (is_float($n) && (is_nan($n))) || $n == 0 ? 0 : $n;
    }

    /** A value safe to hand to App\Support\Money (JS M.money semantics: anything odd → 0). */
    public static function m(mixed $v): BigDecimal|int|float|string|null
    {
        if ($v instanceof BigDecimal || is_int($v) || is_string($v) || $v === null) {
            return $v;
        }
        if (is_float($v)) {
            return is_finite($v) ? $v : null;
        }

        return null;
    }
}
