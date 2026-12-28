<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;
use Throwable;

/**
 * Money helpers (INR, 2-decimal paise) on brick/math BigDecimal.
 * Mirrors apps/api/src/common/money.ts function-for-function.
 *
 * Rounding rule (one rule, used everywhere): compute in full precision, then round
 * HALF_UP (half away from zero) to 2dp at each stored / displayed line item. Never round
 * intermediate ratios (e.g. a per-day rate) before multiplying by a day count.
 *
 * decimal.js (Prisma.Decimal) keeps 20 significant digits on * and /; PRECISION emulates that.
 * Money columns are DECIMAL(14,2); the Money Eloquent cast hands them out as BigDecimal and
 * serializeMoney() turns every BigDecimal in a response into a 2dp JSON number.
 */
final class Money
{
    public const DP = 2;

    /** decimal.js default significant-digit precision. */
    private const PRECISION = 20;

    public static function isDecimal(mixed $value): bool
    {
        return $value instanceof BigDecimal;
    }

    /** Build a BigDecimal. null / '' / NaN / Infinity / garbage become 0. */
    public static function money(BigDecimal|int|float|string|null $value): BigDecimal
    {
        if ($value === null) {
            return BigDecimal::zero();
        }
        if ($value instanceof BigDecimal) {
            return $value;
        }
        if (is_int($value)) {
            return BigDecimal::of($value);
        }
        if (is_float($value)) {
            if (! is_finite($value)) {
                return BigDecimal::zero();
            }
            // shortest round-trip repr (like JS Number#toString), not the 14-digit `precision` cast
            $value = (string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
        }
        $s = trim((string) $value);
        if ($s === '') {
            return BigDecimal::zero();
        }
        try {
            return BigDecimal::of($s);
        } catch (Throwable) {
            return BigDecimal::zero();
        }
    }

    /** Round HALF_UP to 2dp (the one money rounding rule). */
    public static function round2(BigDecimal|int|float|string|null $value): BigDecimal
    {
        return self::money($value)->toScale(self::DP, RoundingMode::HalfUp);
    }

    public static function add(BigDecimal|int|float|string|null ...$values): BigDecimal
    {
        $acc = BigDecimal::zero();
        foreach ($values as $v) {
            $acc = $acc->plus(self::money($v));
        }

        return self::sig($acc);
    }

    public static function sub(BigDecimal|int|float|string|null $a, BigDecimal|int|float|string|null ...$rest): BigDecimal
    {
        $acc = self::money($a);
        foreach ($rest as $v) {
            $acc = $acc->minus(self::money($v));
        }

        return self::sig($acc);
    }

    public static function mul(BigDecimal|int|float|string|null $a, BigDecimal|int|float|string|null $b): BigDecimal
    {
        return self::sig(self::money($a)->multipliedBy(self::money($b)));
    }

    /** Division; a zero / missing divisor yields 0 rather than an error. */
    public static function div(BigDecimal|int|float|string|null $a, BigDecimal|int|float|string|null $b): BigDecimal
    {
        $d = self::money($b);
        if ($d->isZero()) {
            return BigDecimal::zero();
        }

        return self::sig(self::money($a)->dividedBy($d, 80, RoundingMode::HalfUp));
    }

    /** `pct` percent of `base` (unrounded). */
    public static function percentOf(BigDecimal|int|float|string|null $base, BigDecimal|int|float|string|null $pct): BigDecimal
    {
        return self::div(self::mul($base, $pct), 100);
    }

    /** @param iterable<BigDecimal|int|float|string|null> $values */
    public static function sum(iterable $values): BigDecimal
    {
        $acc = BigDecimal::zero();
        foreach ($values as $v) {
            $acc = $acc->plus(self::money($v));
        }

        return self::sig($acc);
    }

    /** Sum a field across rows, e.g. sumBy($lines, fn ($l) => $l->net_pay). */
    public static function sumBy(iterable $rows, callable $pick): BigDecimal
    {
        $acc = BigDecimal::zero();
        foreach ($rows as $r) {
            $acc = $acc->plus(self::money($pick($r)));
        }

        return self::sig($acc);
    }

    public static function max(BigDecimal|int|float|string|null ...$values): BigDecimal
    {
        $best = null;
        foreach ($values as $v) {
            $d = self::money($v);
            if ($best === null || $d->isGreaterThan($best)) {
                $best = $d;
            }
        }

        return $best ?? BigDecimal::zero();
    }

    public static function min(BigDecimal|int|float|string|null ...$values): BigDecimal
    {
        $best = null;
        foreach ($values as $v) {
            $d = self::money($v);
            if ($best === null || $d->isLessThan($best)) {
                $best = $d;
            }
        }

        return $best ?? BigDecimal::zero();
    }

    /** max(0, value) */
    public static function nonNegative(BigDecimal|int|float|string|null $value): BigDecimal
    {
        $d = self::money($value);

        return $d->isNegative() ? BigDecimal::zero() : $d;
    }

    /** Rounded 2dp float for API output / JSON columns / exports (never -0). */
    public static function toNumber(BigDecimal|int|float|string|null $value): float
    {
        $n = self::round2($value)->toFloat();

        return $n == 0.0 ? 0.0 : $n;
    }

    /** Like toNumber but preserves null (for nullable money columns). */
    public static function toNumberOrNull(BigDecimal|int|float|string|null $value): ?float
    {
        return $value === null ? null : self::toNumber($value);
    }

    /** Rounded 2dp BigDecimal for writing to a DECIMAL(14,2) column. */
    public static function toDb(BigDecimal|int|float|string|null $value): BigDecimal
    {
        return self::round2($value);
    }

    /** Nullable variant of toDb. */
    public static function toDbOrNull(BigDecimal|int|float|string|null $value): ?BigDecimal
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::round2($value);
    }

    /** Fixed 2dp string, e.g. "1234.50". */
    public static function toFixed2(BigDecimal|int|float|string|null $value): string
    {
        return (string) self::round2($value);
    }

    /**
     * decimal.js-style toString(): no trailing zeros ("1800", "33.34", "0.1").
     * (BigDecimal::__toString keeps the scale, e.g. "1800.00".)
     */
    public static function toPlain(BigDecimal $value): string
    {
        $s = $value->stripTrailingZeros();

        return (string) ($s->getScale() < 0 ? $s->toScale(0) : $s);
    }

    /**
     * Deep-convert for JSON: every BigDecimal becomes a 2dp number (whole values as int, so the
     * JSON reads 45000 not 45000.0), Eloquent models become camelCase API arrays (Prisma field
     * names), dates become ISO-8601 UTC with milliseconds (JS Date#toJSON), arrays recurse.
     * Plain objects other than those are returned as-is.
     */
    public static function serializeMoney(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if ($value instanceof BigDecimal) {
            $n = self::toNumber($value);

            return floor($n) == $n && abs($n) < 1e15 ? (int) $n : $n;
        }
        if ($value instanceof DateTimeInterface) {
            return \Carbon\CarbonImmutable::instance($value)->utc()->format('Y-m-d\TH:i:s.v\Z');
        }
        if (is_array($value)) {
            return array_map(fn ($v) => self::serializeMoney($v), $value);
        }
        if (is_object($value) && method_exists($value, 'toApi')) {
            return $value->toApi();
        }
        if ($value instanceof \Illuminate\Support\Collection) {
            return array_map(fn ($v) => self::serializeMoney($v), $value->all());
        }
        if ($value instanceof Arrayable) {
            return self::serializeMoney($value->toArray());
        }
        if ($value instanceof JsonSerializable) {
            return self::serializeMoney($value->jsonSerialize());
        }

        return $value;
    }

    /** Emulate decimal.js 20-significant-digit rounding (HALF_UP) when a result exceeds it. */
    private static function sig(BigDecimal $d): BigDecimal
    {
        if ($d->isZero()) {
            return $d;
        }
        $digits = $d->getPrecision();
        if ($digits <= self::PRECISION) {
            return $d;
        }

        return $d->toScale($d->getScale() - ($digits - self::PRECISION), RoundingMode::HalfUp);
    }
}
