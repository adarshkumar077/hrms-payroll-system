<?php

namespace App\Services\Payroll\Statutory;

use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Port of apps/api/src/payroll/statutory/common.ts. */
final class Common
{
    /** Round a contribution line according to a rule-set rounding mode (PAISA | RUPEE | CEIL_RUPEE). */
    public static function roundBy(BigDecimal|int|float|string|null $value, string $mode): BigDecimal
    {
        $d = Money::money($value);

        return match ($mode) {
            'RUPEE' => $d->toScale(0, RoundingMode::HalfUp),
            // Round up to the next whole rupee (values here are never negative).
            'CEIL_RUPEE' => $d->toScale(0, RoundingMode::Ceiling),
            default => Money::round2($d),
        };
    }

    /** Indian FY label for a payroll month: (2026, 3) → "2025-26", (2026, 4) → "2026-27". */
    public static function financialYearOf(int $year, int $month): string
    {
        $start = $month >= 4 ? $year : $year - 1;

        return $start.'-'.str_pad((string) (($start + 1) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** "2026-27" → 2026. */
    public static function financialYearStart(string $fy): int
    {
        return (int) substr($fy, 0, 4);
    }

    /** 0 for April … 11 for March. */
    public static function fyMonthIndex(int $month): int
    {
        return ($month + 8) % 12;
    }

    /** Months left in the FY including the given month (April → 12, March → 1). */
    public static function monthsRemainingInFy(int $month): int
    {
        return 12 - self::fyMonthIndex($month);
    }

    /** @return list<array{year:int,month:int}> FY months before the given payroll month. */
    public static function priorMonthsInFy(int $year, int $month): array
    {
        $startYear = self::financialYearStart(self::financialYearOf($year, $month));
        $out = [];
        for ($i = 0; $i < self::fyMonthIndex($month); $i++) {
            $m = ((3 + $i) % 12) + 1;
            $out[] = ['year' => $m >= 4 ? $startYear : $startYear + 1, 'month' => $m];
        }

        return $out;
    }

    /** @return list<array{year:int,month:int}> earlier months of the ESI contribution period (Apr–Sep / Oct–Mar). */
    public static function priorMonthsInEsiPeriod(int $year, int $month): array
    {
        $out = [];
        $y = $month <= 3 ? $year - 1 : $year;
        $m = ($month >= 4 && $month <= 9) ? 4 : 10;
        while (! ($y === $year && $m === $month) && count($out) < 6) {
            $out[] = ['year' => $y, 'month' => $m];
            $m++;
            if ($m > 12) {
                $m = 1;
                $y++;
            }
        }

        return $out;
    }
}
