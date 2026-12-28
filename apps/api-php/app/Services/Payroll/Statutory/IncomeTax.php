<?php

namespace App\Services\Payroll\Statutory;

use App\Support\Money;
use Brick\Math\BigDecimal;

/** Port of apps/api/src/payroll/statutory/income-tax.ts. */
final class IncomeTax
{
    /** Tax on the slabs (no rebate / surcharge / cess), unrounded. */
    public static function slabTax(BigDecimal|int|float|string|null $income, array $slabs): BigDecimal
    {
        $inc = Money::nonNegative($income);
        $tax = BigDecimal::zero();
        $lower = BigDecimal::zero();
        foreach ($slabs as $slab) {
            if ($inc->isLessThanOrEqualTo($lower)) {
                break;
            }
            $upper = $slab['upTo'] === null ? $inc : Money::min($inc, $slab['upTo']);
            $tax = Money::add($tax, Money::percentOf($upper->minus($lower), $slab['rate']));
            if ($slab['upTo'] === null) {
                break;
            }
            $lower = Money::money($slab['upTo']);
        }

        return $tax;
    }

    /** @return array{slab:BigDecimal,rebate:BigDecimal} */
    private static function taxAfterRebate(BigDecimal $income, array $r): array
    {
        $slab = self::slabTax($income, $r['slabs']);
        $limit = Money::money($r['rebate87A']['incomeLimit']);
        $rebate = BigDecimal::zero();
        if ($income->isLessThanOrEqualTo($limit)) {
            $rebate = Money::min($slab, $r['rebate87A']['maxRebate']);
        } elseif ($r['rebate87A']['marginalRelief']) {
            // Tax payable cannot exceed the income above the rebate limit.
            $excess = $income->minus($limit);
            if ($slab->isGreaterThan($excess)) {
                $rebate = $slab->minus($excess);
            }
        }

        return ['slab' => $slab, 'rebate' => $rebate];
    }

    /** @return array{rate:int|float,threshold:int|float|null,rateBelow:int|float} */
    private static function surchargeRateAt(BigDecimal $income, array $r): array
    {
        $rate = 0;
        $threshold = null;
        $rateBelow = 0;
        foreach ($r['surcharge'] as $s) {
            if ($income->isGreaterThan(Money::money($s['above']))) {
                $rateBelow = $rate;
                $rate = $s['rate'];
                $threshold = $s['above'];
            }
        }

        return ['rate' => $rate, 'threshold' => $threshold, 'rateBelow' => $rateBelow];
    }

    /**
     * Annual tax: slab → 87A rebate (+ marginal relief) → surcharge (+ marginal relief) → cess.
     * Each component rounded HALF_UP to 2dp; totalTax is their exact sum.
     */
    public static function computeAnnualTax(string $regime, BigDecimal|int|float|string|null $annualTaxableIncome, array $rules): array
    {
        $r = $rules['incomeTax']['regimes'][$regime];
        $income = Money::nonNegative($annualTaxableIncome);
        ['slab' => $slab, 'rebate' => $rebate] = self::taxAfterRebate($income, $r);
        $afterRebate = Money::nonNegative($slab->minus($rebate));

        ['rate' => $rate, 'threshold' => $threshold, 'rateBelow' => $rateBelow] = self::surchargeRateAt($income, $r);
        $surcharge = Money::percentOf($afterRebate, $rate);
        if ($rate > 0 && $threshold !== null && $rules['incomeTax']['surchargeMarginalRelief']) {
            $t = Money::money($threshold);
            $at = self::taxAfterRebate($t, $r);
            $taxAtT = Money::nonNegative($at['slab']->minus($at['rebate']));
            $cap = Money::add($taxAtT, Money::percentOf($taxAtT, $rateBelow), $income->minus($t));
            if (Money::add($afterRebate, $surcharge)->isGreaterThan($cap)) {
                $surcharge = Money::nonNegative(Money::sub($cap, $afterRebate));
            }
        }

        $slabR = Money::round2($slab);
        $rebateR = Money::round2($rebate);
        $afterRebateR = Money::nonNegative($slabR->minus($rebateR));
        $surchargeR = Money::round2($surcharge);
        $cess = Money::round2(Money::percentOf($afterRebateR->plus($surchargeR), $rules['incomeTax']['cessPercent']));

        return [
            'regime' => $regime,
            'taxableIncome' => Money::round2($income),
            'slabTax' => $slabR,
            'rebate' => $rebateR,
            'taxAfterRebate' => $afterRebateR,
            'surchargeRate' => $rate,
            'surcharge' => $surchargeR,
            'cess' => $cess,
            'totalTax' => Money::add($afterRebateR, $surchargeR, $cess),
        ];
    }

    /** gross − standard deduction − (old regime) declared deductions − PT; never negative, 2dp. */
    public static function computeTaxableIncome(
        string $regime,
        BigDecimal|int|float|string|null $annualGross,
        array $rules,
        BigDecimal|int|float|string|null $declaredDeductions = null,
        BigDecimal|int|float|string|null $professionalTaxAnnual = null,
    ): BigDecimal {
        $r = $rules['incomeTax']['regimes'][$regime];
        $taxable = Money::sub($annualGross, $r['standardDeduction']);
        if ($r['allowsChapterVIADeductions']) {
            $taxable = Money::sub($taxable, Money::nonNegative($declaredDeductions), Money::nonNegative($professionalTaxAnnual));
        }

        return Money::round2(Money::nonNegative($taxable));
    }

    /** @return array{projectedAnnualGross:BigDecimal,monthsRemaining:int} */
    public static function projectAnnualIncome(BigDecimal|int|float|string|null $monthlyTaxableGross, int $month, BigDecimal|int|float|string|null $priorTaxableGross = null): array
    {
        $monthsRemaining = Common::monthsRemainingInFy($month);
        $projected = Money::round2(Money::add($priorTaxableGross, Money::mul(Money::nonNegative($monthlyTaxableGross), $monthsRemaining)));

        return ['projectedAnnualGross' => $projected, 'monthsRemaining' => $monthsRemaining];
    }

    /**
     * Monthly TDS = (projected annual tax − TDS already deducted) ÷ months remaining, ≥ 0, rounded
     * per incomeTax.monthlyTdsRounding.
     *
     * @param  array{regime:string,rules:array,month:int,monthlyTaxableGross:mixed,priorTaxableGross?:mixed,priorTdsDeducted?:mixed,declaredDeductions?:mixed,monthlyProfessionalTax?:mixed,priorProfessionalTax?:mixed}  $in
     * @return array{monthlyTds:BigDecimal,projectedAnnualGross:BigDecimal,monthsRemaining:int,annualTax:array,priorTdsDeducted:BigDecimal}
     */
    public static function computeMonthlyTds(array $in): array
    {
        $rules = $in['rules'];
        ['projectedAnnualGross' => $projected, 'monthsRemaining' => $monthsRemaining] =
            self::projectAnnualIncome($in['monthlyTaxableGross'], $in['month'], $in['priorTaxableGross'] ?? null);
        $ptAnnual = Money::add($in['priorProfessionalTax'] ?? null, Money::mul(Money::nonNegative($in['monthlyProfessionalTax'] ?? null), $monthsRemaining));
        $taxable = self::computeTaxableIncome($in['regime'], $projected, $rules, $in['declaredDeductions'] ?? null, $ptAnnual);
        $annualTax = self::computeAnnualTax($in['regime'], $taxable, $rules);
        $prior = Money::round2(Money::nonNegative($in['priorTdsDeducted'] ?? null));
        $balance = Money::nonNegative($annualTax['totalTax']->minus($prior));
        $monthlyTds = Common::roundBy(Money::div($balance, $monthsRemaining), $rules['incomeTax']['monthlyTdsRounding']);

        return [
            'monthlyTds' => $monthlyTds,
            'projectedAnnualGross' => $projected,
            'monthsRemaining' => $monthsRemaining,
            'annualTax' => $annualTax,
            'priorTdsDeducted' => $prior,
        ];
    }
}
