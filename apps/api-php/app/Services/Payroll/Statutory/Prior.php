<?php

namespace App\Services\Payroll\Statutory;

use App\Support\Money;
use Brick\Math\BigDecimal;

/** Port of apps/api/src/payroll/statutory/prior.ts. */
final class Prior
{
    private const NON_TAXABLE_EARNINGS = ['REIMB'];

    private static function key(int $y, int $m): int
    {
        return $y * 100 + $m;
    }

    /**
     * Sum what was already paid / deducted this FY (approved or locked runs only).
     *
     * @param  list<array{year:int,month:int,earnings:array,deductions:array,grossEarnings:mixed,statutory?:?array}>  $lines
     * @param  list<array{year:int,month:int}>  $esiPeriodMonths
     * @return array{priorTaxableGross:BigDecimal,priorTdsDeducted:BigDecimal,priorProfessionalTax:BigDecimal,esiPeriodEligible:?bool}
     */
    public static function summarize(array $lines, array $esiPeriodMonths = []): array
    {
        $taxable = BigDecimal::zero();
        $tds = BigDecimal::zero();
        $pt = BigDecimal::zero();
        foreach ($lines as $l) {
            $st = $l['statutory'] ?? null;
            if (is_array($st) && array_key_exists('monthlyGross', $st) && $st['monthlyGross'] !== null) {
                $taxable = Money::add($taxable, $st['monthlyGross']);
            } else {
                $reimb = Money::sumBy(array_filter($l['earnings'], fn ($e) => in_array($e['code'] ?? null, self::NON_TAXABLE_EARNINGS, true)), fn ($e) => self::amt($e));
                $taxable = Money::add($taxable, Money::nonNegative(Money::sub($l['grossEarnings'], $reimb)));
            }
            $tds = Money::add($tds, Money::sumBy(array_filter($l['deductions'], fn ($d) => ($d['code'] ?? null) === 'TDS'), fn ($d) => self::amt($d)));
            $pt = Money::add($pt, Money::sumBy(array_filter($l['deductions'], fn ($d) => ($d['code'] ?? null) === 'PT'), fn ($d) => self::amt($d)));
        }

        $periodKeys = array_map(fn ($p) => self::key($p['year'], $p['month']), $esiPeriodMonths);
        $inPeriod = array_values(array_filter($lines, fn ($l) => in_array(self::key($l['year'], $l['month']), $periodKeys, true)
            && is_array($l['statutory'] ?? null) && ($l['statutory']['esi'] ?? null) !== null));
        usort($inPeriod, fn ($a, $b) => self::key($a['year'], $a['month']) <=> self::key($b['year'], $b['month']));
        $first = $inPeriod[0] ?? null;
        $esiPeriodEligible = ($first && (($first['statutory']['esi']['applicable'] ?? null) === true)) ? true : null;

        return [
            'priorTaxableGross' => Money::round2($taxable),
            'priorTdsDeducted' => Money::round2($tds),
            'priorProfessionalTax' => Money::round2($pt),
            'esiPeriodEligible' => $esiPeriodEligible,
        ];
    }

    /** JSON item amount: numbers only (a JS `amount` that is not a number would feed garbage → 0). */
    private static function amt(array $item): mixed
    {
        $a = $item['amount'] ?? null;

        return (is_int($a) || is_float($a) || is_string($a)) ? $a : null;
    }

    /**
     * Adds an opening balance (taxable_gross / tds_deducted / professional_tax) to the prior summary.
     *
     * @param  array{taxableGross:mixed,tdsDeducted:mixed,professionalTax:mixed}|null  $opening
     */
    public static function applyOpeningBalance(array $prior, ?array $opening): array
    {
        if (! $opening) {
            return $prior;
        }

        return array_merge($prior, [
            'priorTaxableGross' => Money::round2(Money::add($prior['priorTaxableGross'], Money::nonNegative(Money::money($opening['taxableGross'])))),
            'priorTdsDeducted' => Money::round2(Money::add($prior['priorTdsDeducted'], Money::nonNegative(Money::money($opening['tdsDeducted'])))),
            'priorProfessionalTax' => Money::round2(Money::add($prior['priorProfessionalTax'], Money::nonNegative(Money::money($opening['professionalTax'])))),
        ]);
    }
}
