<?php

namespace App\Services\Employees\Payroll;

use App\Exceptions\ApiException;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Statutory payroll engine (India): PF, ESI, professional tax, income tax / TDS.
 * Port of apps/api/src/payroll/statutory/{common,contributions,income-tax,defaults,types}.ts used by
 * the employee payroll-config preview. Rules are plain arrays (the JSON stored in
 * `statutory_rule_sets.rules`). All amounts BigDecimal (HALF_UP, see App\Support\Money).
 */
final class Statutory
{
    public const PT_STATE_CODES = ['NONE', 'MH', 'KA', 'WB', 'TN', 'TS', 'AP', 'GJ'];

    // ----------------------------------------------------------------- common

    /** Round a contribution line per a rule-set rounding mode (PAISA | RUPEE | CEIL_RUPEE). */
    public static function roundBy(BigDecimal|int|float|string|null $value, string $mode): BigDecimal
    {
        $d = Money::money($value);

        return match ($mode) {
            'RUPEE' => $d->toScale(0, RoundingMode::HalfUp),
            'CEIL_RUPEE' => $d->toScale(0, RoundingMode::Ceiling),
            default => Money::round2($d),
        };
    }

    /** Indian FY label for a payroll month: (2026, 3) -> "2025-26", (2026, 4) -> "2026-27". */
    public static function financialYearOf(int $year, int $month): string
    {
        $start = $month >= 4 ? $year : $year - 1;

        return $start.'-'.str_pad((string) (($start + 1) % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function fyMonthIndex(int $month): int
    {
        return ($month + 8) % 12;
    }

    public static function monthsRemainingInFy(int $month): int
    {
        return 12 - self::fyMonthIndex($month);
    }

    // --------------------------------------------------------------- defaults

    /** @return array<string,mixed> */
    public static function defaultRules(string $financialYear): array
    {
        return [
            'financialYear' => $financialYear,
            'verifyWithCA' => true,
            'incomeTax' => [
                'regimes' => [
                    'NEW' => [
                        'slabs' => [
                            ['upTo' => 400000, 'rate' => 0], ['upTo' => 800000, 'rate' => 5], ['upTo' => 1200000, 'rate' => 10],
                            ['upTo' => 1600000, 'rate' => 15], ['upTo' => 2000000, 'rate' => 20], ['upTo' => 2400000, 'rate' => 25],
                            ['upTo' => null, 'rate' => 30],
                        ],
                        'standardDeduction' => 75000,
                        'rebate87A' => ['incomeLimit' => 1200000, 'maxRebate' => 60000, 'marginalRelief' => true],
                        'surcharge' => [['above' => 5000000, 'rate' => 10], ['above' => 10000000, 'rate' => 15], ['above' => 20000000, 'rate' => 25]],
                        'allowsChapterVIADeductions' => false,
                    ],
                    'OLD' => [
                        'slabs' => [
                            ['upTo' => 250000, 'rate' => 0], ['upTo' => 500000, 'rate' => 5], ['upTo' => 1000000, 'rate' => 20],
                            ['upTo' => null, 'rate' => 30],
                        ],
                        'standardDeduction' => 50000,
                        'rebate87A' => ['incomeLimit' => 500000, 'maxRebate' => 12500, 'marginalRelief' => false],
                        'surcharge' => [
                            ['above' => 5000000, 'rate' => 10], ['above' => 10000000, 'rate' => 15],
                            ['above' => 20000000, 'rate' => 25], ['above' => 50000000, 'rate' => 37],
                        ],
                        'allowsChapterVIADeductions' => true,
                    ],
                ],
                'cessPercent' => 4,
                'surchargeMarginalRelief' => true,
                'monthlyTdsRounding' => 'RUPEE',
            ],
            'pf' => [
                'wageCeiling' => 15000, 'restrictToWageCeiling' => true, 'employeePercent' => 12, 'employerPercent' => 12,
                'epsPercent' => 8.33, 'epsWageCeiling' => 15000, 'rounding' => 'RUPEE',
            ],
            'esi' => [
                'grossThreshold' => 21000, 'employeePercent' => 0.75, 'employerPercent' => 3.25,
                'contributionPeriods' => true, 'rounding' => 'CEIL_RUPEE',
            ],
            'professionalTax' => self::ptDefaults(),
            'notes' => [
                'Default values — VERIFY WITH CA BEFORE GO-LIVE.',
                'Old regime slabs are for individuals below 60; senior-citizen slabs are not modelled.',
            ],
        ];
    }

    /** @return array<string,array<string,mixed>> */
    private static function ptDefaults(): array
    {
        return [
            'NONE' => ['name' => 'Not applicable / no PT', 'periodicity' => 'MONTHLY', 'slabs' => []],
            'MH' => [
                'name' => 'Maharashtra', 'periodicity' => 'MONTHLY',
                'slabs' => [['upTo' => 7500, 'amount' => 0], ['upTo' => 10000, 'amount' => 175], ['upTo' => null, 'amount' => 200, 'monthOverrides' => ['2' => 300]]],
                'femaleSlabs' => [['upTo' => 25000, 'amount' => 0], ['upTo' => null, 'amount' => 200, 'monthOverrides' => ['2' => 300]]],
                'notes' => 'Annual cap ₹2,500: ₹200 × 11 + ₹300 in February. Women earning ≤ ₹25,000 exempt.',
            ],
            'KA' => [
                'name' => 'Karnataka', 'periodicity' => 'MONTHLY',
                'slabs' => [['upTo' => 24999, 'amount' => 0], ['upTo' => null, 'amount' => 200, 'monthOverrides' => ['2' => 300]]],
                'notes' => 'Gross ≥ ₹25,000: ₹200/month; ₹300 in February (2025 amendment, annual ₹2,500).',
            ],
            'WB' => [
                'name' => 'West Bengal', 'periodicity' => 'MONTHLY',
                'slabs' => [['upTo' => 10000, 'amount' => 0], ['upTo' => 15000, 'amount' => 110], ['upTo' => 25000, 'amount' => 130], ['upTo' => 40000, 'amount' => 150], ['upTo' => null, 'amount' => 200]],
            ],
            'TN' => [
                'name' => 'Tamil Nadu', 'periodicity' => 'HALF_YEARLY',
                'slabs' => [['upTo' => 21000, 'amount' => 0], ['upTo' => 30000, 'amount' => 180], ['upTo' => 45000, 'amount' => 425], ['upTo' => 60000, 'amount' => 930], ['upTo' => 75000, 'amount' => 1025], ['upTo' => null, 'amount' => 1250]],
                'notes' => 'Statute levies PT on half-yearly income (Apr–Sep, Oct–Mar). Engine deducts the monthly '
                    .'equivalent: monthly gross × 6 is matched to the slab and the half-yearly amount ÷ 6 is deducted. '
                    .'Rates vary by local body (Chennai shown).',
            ],
            'TS' => ['name' => 'Telangana', 'periodicity' => 'MONTHLY', 'slabs' => [['upTo' => 15000, 'amount' => 0], ['upTo' => 20000, 'amount' => 150], ['upTo' => null, 'amount' => 200]]],
            'AP' => ['name' => 'Andhra Pradesh', 'periodicity' => 'MONTHLY', 'slabs' => [['upTo' => 15000, 'amount' => 0], ['upTo' => 20000, 'amount' => 150], ['upTo' => null, 'amount' => 200]]],
            'GJ' => ['name' => 'Gujarat', 'periodicity' => 'MONTHLY', 'slabs' => [['upTo' => 11999, 'amount' => 0], ['upTo' => null, 'amount' => 200]]],
        ];
    }

    /**
     * Validate JSON from the DB into rules (structural check like parseStatutoryRules).
     *
     * @return array<string,mixed>
     */
    public static function parseRules(mixed $v): array
    {
        $fail = fn (string $path, string $msg) => throw new \InvalidArgumentException("Invalid statutory rules at $path: $msg");
        $need = function (mixed $x, string $path, string $type) use ($fail) {
            $ok = match ($type) {
                'object' => is_array($x) && ($x === [] || ! array_is_list($x)),
                'array' => is_array($x) && array_is_list($x),
                'number' => (is_int($x) || is_float($x)),
                'bool' => is_bool($x),
                'string' => is_string($x),
            };
            if (! $ok) {
                $fail($path, "expected $type");
            }
        };
        $need($v, '$', 'object');
        foreach (['incomeTax', 'pf', 'esi', 'professionalTax'] as $k) {
            $need($v[$k] ?? null, '$.'.$k, 'object');
        }
        $need($v['financialYear'] ?? null, '$.financialYear', 'string');
        if (! preg_match('/^\d{4}-\d{2}$/', $v['financialYear'])) {
            $fail('$.financialYear', 'expected e.g. "2026-27"');
        }
        $need($v['verifyWithCA'] ?? null, '$.verifyWithCA', 'bool');
        $it = $v['incomeTax'];
        $need($it['regimes'] ?? null, '$.incomeTax.regimes', 'object');
        foreach (['NEW', 'OLD'] as $r) {
            $reg = $it['regimes'][$r] ?? null;
            $need($reg, "\$.incomeTax.regimes.$r", 'object');
            $need($reg['slabs'] ?? null, "\$.incomeTax.regimes.$r.slabs", 'array');
            $need($reg['standardDeduction'] ?? null, "\$.incomeTax.regimes.$r.standardDeduction", 'number');
            $need($reg['rebate87A'] ?? null, "\$.incomeTax.regimes.$r.rebate87A", 'object');
            $need($reg['surcharge'] ?? null, "\$.incomeTax.regimes.$r.surcharge", 'array');
            $need($reg['allowsChapterVIADeductions'] ?? null, "\$.incomeTax.regimes.$r.allowsChapterVIADeductions", 'bool');
            if (! $reg['slabs']) {
                $fail("\$.incomeTax.regimes.$r.slabs", 'at least one slab required');
            }
            // `?? x` would treat an explicit null ("open-ended") as missing, so check the key.
            $last = $reg['slabs'][count($reg['slabs']) - 1] ?? null;
            if (! is_array($last) || ! array_key_exists('upTo', $last) || $last['upTo'] !== null) {
                $fail("\$.incomeTax.regimes.$r.slabs", 'last slab must be open-ended (upTo: null)');
            }
        }
        $need($it['cessPercent'] ?? null, '$.incomeTax.cessPercent', 'number');
        $need($it['surchargeMarginalRelief'] ?? null, '$.incomeTax.surchargeMarginalRelief', 'bool');
        if (! in_array($it['monthlyTdsRounding'] ?? null, ['PAISA', 'RUPEE', 'CEIL_RUPEE'], true)) {
            $fail('$.incomeTax.monthlyTdsRounding', 'expected PAISA | RUPEE | CEIL_RUPEE');
        }
        foreach (['wageCeiling', 'employeePercent', 'employerPercent', 'epsPercent', 'epsWageCeiling'] as $k) {
            $need($v['pf'][$k] ?? null, '$.pf.'.$k, 'number');
        }
        $need($v['pf']['restrictToWageCeiling'] ?? null, '$.pf.restrictToWageCeiling', 'bool');
        foreach (['grossThreshold', 'employeePercent', 'employerPercent'] as $k) {
            $need($v['esi'][$k] ?? null, '$.esi.'.$k, 'number');
        }
        $need($v['esi']['contributionPeriods'] ?? null, '$.esi.contributionPeriods', 'bool');
        foreach (['pf', 'esi'] as $k) {
            if (! in_array($v[$k]['rounding'] ?? null, ['PAISA', 'RUPEE', 'CEIL_RUPEE'], true)) {
                $fail("\$.$k.rounding", 'expected PAISA | RUPEE | CEIL_RUPEE');
            }
        }
        foreach ($v['professionalTax'] as $code => $p) {
            $need($p, "\$.professionalTax.$code", 'object');
            if (! in_array($p['periodicity'] ?? null, ['MONTHLY', 'HALF_YEARLY'], true)) {
                $fail("\$.professionalTax.$code.periodicity", 'expected MONTHLY | HALF_YEARLY');
            }
            $need($p['slabs'] ?? null, "\$.professionalTax.$code.slabs", 'array');
        }

        return $v;
    }

    // ---------------------------------------------------------- contributions

    /** @return array{actualWage:BigDecimal,pfWage:BigDecimal,employee:BigDecimal,employerTotal:BigDecimal,employerEps:BigDecimal,employerEpf:BigDecimal} */
    public static function computePf(mixed $basicPlusDa, array $rules): array
    {
        $pf = $rules['pf'];
        $actualWage = Money::round2(Money::nonNegative($basicPlusDa));
        $pfWage = $pf['restrictToWageCeiling'] ? Money::min($actualWage, $pf['wageCeiling']) : $actualWage;
        $employee = self::roundBy(Money::percentOf($pfWage, $pf['employeePercent']), $pf['rounding']);
        $employerTotal = self::roundBy(Money::percentOf($pfWage, $pf['employerPercent']), $pf['rounding']);
        $epsWage = Money::min($pfWage, $pf['epsWageCeiling']);
        $employerEps = Money::min(self::roundBy(Money::percentOf($epsWage, $pf['epsPercent']), $pf['rounding']), $employerTotal);
        $employerEpf = Money::nonNegative($employerTotal->minus($employerEps));

        return compact('actualWage', 'pfWage', 'employee', 'employerTotal', 'employerEps', 'employerEpf');
    }

    /** @return array{applicable:bool,basis:string,gross:BigDecimal,employee:BigDecimal,employer:BigDecimal} */
    public static function computeEsi(mixed $monthlyGross, array $rules, ?bool $periodEligible = null): array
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
            'applicable' => true, 'basis' => $basis, 'gross' => $gross,
            'employee' => self::roundBy(Money::percentOf($gross, $esi['employeePercent']), $esi['rounding']),
            'employer' => self::roundBy(Money::percentOf($gross, $esi['employerPercent']), $esi['rounding']),
        ];
    }

    /** @return array{stateCode:string,known:bool,amount:BigDecimal} */
    public static function computePt(mixed $monthlyGross, ?string $stateCode, int $month, array $rules, ?string $gender = null): array
    {
        $code = strtoupper($stateCode ?: 'NONE');
        $state = $rules['professionalTax'][$code] ?? null;
        $zero = BigDecimal::zero();
        if (! $state) {
            return ['stateCode' => $code, 'known' => false, 'amount' => $zero];
        }
        $gross = Money::round2(Money::nonNegative($monthlyGross));
        $female = str_starts_with(strtoupper(trim($gender ?? '')), 'F');
        $slabs = $female && ! empty($state['femaleSlabs']) ? $state['femaleSlabs'] : $state['slabs'];
        if (! $slabs || $gross->isZero()) {
            return ['stateCode' => $code, 'known' => true, 'amount' => $zero];
        }
        $pick = function (BigDecimal $income) use ($slabs) {
            foreach ($slabs as $s) {
                if ($s['upTo'] === null || $income->isLessThanOrEqualTo(Money::money($s['upTo']))) {
                    return $s;
                }
            }

            return null;
        };
        if (($state['periodicity'] ?? 'MONTHLY') === 'HALF_YEARLY') {
            $slab = $pick($gross->multipliedBy(6));

            return ['stateCode' => $code, 'known' => true, 'amount' => Money::round2(Money::div($slab['amount'] ?? 0, 6))];
        }
        $slab = $pick($gross);
        if (! $slab) {
            return ['stateCode' => $code, 'known' => true, 'amount' => $zero];
        }
        $override = $slab['monthOverrides'][(string) $month] ?? null;

        return ['stateCode' => $code, 'known' => true, 'amount' => Money::round2($override ?? $slab['amount'])];
    }

    // ------------------------------------------------------------- income tax

    public static function slabTax(mixed $income, array $slabs): BigDecimal
    {
        $inc = Money::nonNegative($income);
        $tax = BigDecimal::zero();
        $lower = BigDecimal::zero();
        foreach ($slabs as $slab) {
            if ($inc->isLessThanOrEqualTo($lower)) {
                break;
            }
            $upper = $slab['upTo'] === null ? $inc : Money::min($inc, $slab['upTo']);
            $tax = $tax->plus(Money::percentOf($upper->minus($lower), $slab['rate']));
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
        $rb = $r['rebate87A'];
        $rebate = BigDecimal::zero();
        if ($income->isLessThanOrEqualTo(Money::money($rb['incomeLimit']))) {
            $rebate = Money::min($slab, $rb['maxRebate']);
        } elseif ($rb['marginalRelief']) {
            $excess = $income->minus(Money::money($rb['incomeLimit']));
            if ($slab->isGreaterThan($excess)) {
                $rebate = $slab->minus($excess);
            }
        }

        return ['slab' => $slab, 'rebate' => $rebate];
    }

    /** @return array<string,mixed> */
    public static function computeAnnualTax(string $regime, mixed $annualTaxableIncome, array $rules): array
    {
        $r = $rules['incomeTax']['regimes'][$regime];
        $income = Money::nonNegative($annualTaxableIncome);
        ['slab' => $slab, 'rebate' => $rebate] = self::taxAfterRebate($income, $r);
        $afterRebate = Money::nonNegative($slab->minus($rebate));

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
        $surcharge = Money::percentOf($afterRebate, $rate);
        if ($rate > 0 && $threshold !== null && $rules['incomeTax']['surchargeMarginalRelief']) {
            $t = Money::money($threshold);
            $atT = self::taxAfterRebate($t, $r);
            $taxAtT = Money::nonNegative($atT['slab']->minus($atT['rebate']));
            $cap = $taxAtT->plus(Money::percentOf($taxAtT, $rateBelow))->plus($income->minus($t));
            if ($afterRebate->plus($surcharge)->isGreaterThan($cap)) {
                $surcharge = Money::nonNegative($cap->minus($afterRebate));
            }
        }

        $slabR = Money::round2($slab);
        $rebateR = Money::round2($rebate);
        $afterRebateR = Money::nonNegative($slabR->minus($rebateR));
        $surchargeR = Money::round2($surcharge);
        $cess = Money::round2(Money::percentOf($afterRebateR->plus($surchargeR), $rules['incomeTax']['cessPercent']));

        return [
            'regime' => $regime, 'taxableIncome' => Money::round2($income), 'slabTax' => $slabR, 'rebate' => $rebateR,
            'taxAfterRebate' => $afterRebateR, 'surchargeRate' => $rate, 'surcharge' => $surchargeR, 'cess' => $cess,
            'totalTax' => Money::add($afterRebateR, $surchargeR, $cess),
        ];
    }

    public static function computeTaxableIncome(string $regime, mixed $annualGross, array $rules, mixed $declared = null, mixed $ptAnnual = null): BigDecimal
    {
        $r = $rules['incomeTax']['regimes'][$regime];
        $taxable = Money::sub($annualGross, $r['standardDeduction']);
        if ($r['allowsChapterVIADeductions']) {
            $taxable = $taxable->minus(Money::nonNegative($declared))->minus(Money::nonNegative($ptAnnual));
        }

        return Money::round2(Money::nonNegative($taxable));
    }

    /** @return array<string,mixed> */
    public static function computeMonthlyTds(string $regime, array $rules, int $month, mixed $monthlyTaxableGross, mixed $priorTaxableGross = null, mixed $priorTdsDeducted = null, mixed $declared = null, mixed $monthlyPt = null, mixed $priorPt = null): array
    {
        $monthsRemaining = self::monthsRemainingInFy($month);
        $projected = Money::round2(Money::add($priorTaxableGross, Money::mul(Money::nonNegative($monthlyTaxableGross), $monthsRemaining)));
        $ptAnnual = Money::add($priorPt, Money::mul(Money::nonNegative($monthlyPt), $monthsRemaining));
        $taxable = self::computeTaxableIncome($regime, $projected, $rules, $declared, $ptAnnual);
        $annualTax = self::computeAnnualTax($regime, $taxable, $rules);
        $prior = Money::round2(Money::nonNegative($priorTdsDeducted));
        $balance = Money::nonNegative($annualTax['totalTax']->minus($prior));
        $monthly = self::roundBy(Money::div($balance, $monthsRemaining), $rules['incomeTax']['monthlyTdsRounding']);

        return [
            'monthlyTds' => $monthly, 'projectedAnnualGross' => $projected, 'monthsRemaining' => $monthsRemaining,
            'annualTax' => $annualTax, 'priorTdsDeducted' => $prior,
        ];
    }

    /**
     * Active rules for a company + FY (DB row if active and valid, else defaults).
     *
     * @return array<string,mixed> rules
     */
    public static function rulesFor(string $companyId, string $financialYear): array
    {
        $row = \Illuminate\Support\Facades\DB::table('statutory_rule_sets')
            ->where('company_id', $companyId)->where('financial_year', $financialYear)->first();
        if (! $row || ! $row->is_active) {
            return self::defaultRules($financialYear);
        }
        try {
            $rules = self::parseRules(json_decode($row->rules, true));
        } catch (\InvalidArgumentException $e) {
            throw new ApiException(400, "Statutory rules for FY $financialYear are invalid: ".$e->getMessage());
        }
        $rules['financialYear'] = $financialYear;
        $rules['verifyWithCA'] = (bool) $row->verify_with_ca || $rules['verifyWithCA'];

        return $rules;
    }
}
