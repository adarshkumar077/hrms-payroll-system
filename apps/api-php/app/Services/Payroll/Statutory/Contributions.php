<?php

namespace App\Services\Payroll\Statutory;

use App\Support\Money;
use Brick\Math\BigDecimal;

/** Port of apps/api/src/payroll/statutory/contributions.ts (PF, ESI, PT). */
final class Contributions
{
    /**
     * Provident Fund. basicPlusDa = Basic + DA for the month (after LOP).
     *
     * @return array{actualWage:BigDecimal,pfWage:BigDecimal,employee:BigDecimal,employerTotal:BigDecimal,employerEps:BigDecimal,employerEpf:BigDecimal}
     */
    public static function computePf(BigDecimal|int|float|string|null $basicPlusDa, array $rules, ?bool $restrictToWageCeiling = null): array
    {
        $pf = $rules['pf'];
        $actualWage = Money::round2(Money::nonNegative($basicPlusDa));
        $restrict = $restrictToWageCeiling ?? $pf['restrictToWageCeiling'];
        $pfWage = $restrict ? Money::min($actualWage, $pf['wageCeiling']) : $actualWage;
        $employee = Common::roundBy(Money::percentOf($pfWage, $pf['employeePercent']), $pf['rounding']);
        $employerTotal = Common::roundBy(Money::percentOf($pfWage, $pf['employerPercent']), $pf['rounding']);
        $epsWage = Money::min($pfWage, $pf['epsWageCeiling']);
        $employerEps = Money::min(Common::roundBy(Money::percentOf($epsWage, $pf['epsPercent']), $pf['rounding']), $employerTotal);
        $employerEpf = Money::nonNegative($employerTotal->minus($employerEps));

        return compact('actualWage', 'pfWage', 'employee', 'employerTotal', 'employerEps', 'employerEpf');
    }

    /**
     * ESI: applies when monthly gross ≤ threshold; with contribution periods an employee covered at
     * the start of the period stays covered (pass periodEligible).
     *
     * @return array{applicable:bool,basis:string,gross:BigDecimal,employee:BigDecimal,employer:BigDecimal}
     */
    public static function computeEsi(BigDecimal|int|float|string|null $monthlyGross, array $rules, ?bool $periodEligible = null): array
    {
        $esi = $rules['esi'];
        $gross = Money::round2(Money::nonNegative($monthlyGross));
        $zero = BigDecimal::zero();
        if ($gross->isZero()) {
            return ['applicable' => false, 'basis' => 'NO_WAGES', 'gross' => $gross, 'employee' => $zero, 'employer' => $zero];
        }
        $basis = 'THRESHOLD';
        if ($esi['contributionPeriods'] && $periodEligible !== null) {
            $applicable = $periodEligible;
            $basis = 'CONTRIBUTION_PERIOD';
        } else {
            $applicable = $gross->isLessThanOrEqualTo(Money::money($esi['grossThreshold']));
        }
        if (! $applicable) {
            return ['applicable' => false, 'basis' => $basis, 'gross' => $gross, 'employee' => $zero, 'employer' => $zero];
        }

        return [
            'applicable' => true,
            'basis' => $basis,
            'gross' => $gross,
            'employee' => Common::roundBy(Money::percentOf($gross, $esi['employeePercent']), $esi['rounding']),
            'employer' => Common::roundBy(Money::percentOf($gross, $esi['employerPercent']), $esi['rounding']),
        ];
    }

    private static function pickSlab(array $slabs, BigDecimal $income): ?array
    {
        foreach ($slabs as $s) {
            if ($s['upTo'] === null || $income->isLessThanOrEqualTo(Money::money($s['upTo']))) {
                return $s;
            }
        }

        return null;
    }

    /**
     * Monthly professional tax from the state's slab table (HALF_YEARLY: gross × 6 vs slab, amount ÷ 6).
     *
     * @return array{stateCode:string,known:bool,amount:BigDecimal}
     */
    public static function computePt(BigDecimal|int|float|string|null $monthlyGross, ?string $stateCode, int $month, array $rules, ?string $gender = null): array
    {
        $code = strtoupper(($stateCode === null || $stateCode === '') ? 'NONE' : $stateCode);
        $state = $rules['professionalTax'][$code] ?? null;
        $zero = BigDecimal::zero();
        if (! $state) {
            return ['stateCode' => $code, 'known' => false, 'amount' => $zero];
        }
        $gross = Money::round2(Money::nonNegative($monthlyGross));
        $female = str_starts_with(strtoupper(trim($gender ?? '')), 'F');
        $slabs = ($female && ! empty($state['femaleSlabs'])) ? $state['femaleSlabs'] : $state['slabs'];
        if (! $slabs || $gross->isZero()) {
            return ['stateCode' => $code, 'known' => true, 'amount' => $zero];
        }
        if ($state['periodicity'] === 'HALF_YEARLY') {
            $slab = self::pickSlab($slabs, $gross->multipliedBy(6));

            return ['stateCode' => $code, 'known' => true, 'amount' => Money::round2(Money::div($slab['amount'] ?? 0, 6))];
        }
        $slab = self::pickSlab($slabs, $gross);
        if (! $slab) {
            return ['stateCode' => $code, 'known' => true, 'amount' => $zero];
        }
        $override = $slab['monthOverrides'][(string) $month] ?? null;

        return ['stateCode' => $code, 'known' => true, 'amount' => Money::round2($override ?? $slab['amount'])];
    }
}
