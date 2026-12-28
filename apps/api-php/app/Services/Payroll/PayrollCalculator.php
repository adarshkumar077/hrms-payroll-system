<?php

namespace App\Services\Payroll;

use App\Services\Payroll\Statutory\Common;
use App\Services\Payroll\Statutory\Contributions;
use App\Services\Payroll\Statutory\Defaults;
use App\Services\Payroll\Statutory\IncomeTax;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Port of apps/api/src/payroll/payroll-calculator.ts. All money goes through App\Support\Money
 * (BigDecimal); JS numbers only appear at the boundary (config JSON, returned shapes as floats).
 *
 * Config shape (employee_payroll_configs.config_json): see EmployeePayrollConfigJson in Node.
 * Statutory context keys: rules, year, month, taxRegime?, declaredDeductions?, ptState?, gender?,
 * monthlyGross?, pfWage?, priorTaxableGross?, priorTdsDeducted?, priorProfessionalTax?, esiPeriodEligible?
 */
final class PayrollCalculator
{
    public const ESD_DEFAULT_AMOUNT = 500;

    /** @deprecated flat 1% TDS (legacy JSON marker only). */
    public const TDS_PERCENT = 1;

    private static function roundMoney(mixed $value): float
    {
        return Money::toNumber(Js::m($value));
    }

    /** Actual calendar days in a month (1–12), leap years handled; 30 for invalid input. */
    public static function calendarDaysInMonth(int $year, int $month): int
    {
        if ($month < 1 || $month > 12) {
            return 30;
        }

        return cal_days_in_month(CAL_GREGORIAN, $month, $year);
    }

    public static function defaultPayrollConfigJson(): array
    {
        return [
            'allowances' => [
                'basic' => 0, 'hra' => 0, 'medical' => 0, 'travel' => 0, 'internet' => 0,
                'overtime' => 0, 'bonus' => 0, 'incentive' => 0, 'special' => 0, 'custom' => [],
            ],
            'deductions' => [
                'pf' => ['enabled' => false, 'mode' => 'statutory', 'value' => 0],
                'tds' => ['enabled' => true, 'mode' => 'statutory'],
                'esi' => ['enabled' => false, 'mode' => 'statutory'],
                'esd' => [
                    'enabled' => false,
                    'amount' => self::ESD_DEFAULT_AMOUNT,
                    'type' => 'monthly',
                    'totalAmount' => self::ESD_DEFAULT_AMOUNT,
                    'deductedToDate' => 0,
                ],
                'professionalTax' => ['enabled' => true, 'mode' => 'statutory', 'amount' => 0],
                'custom' => [],
            ],
        ];
    }

    private static function isObj(mixed $v): bool
    {
        return is_array($v);
    }

    public static function normalizeEsd(mixed $raw): array
    {
        $base = self::defaultPayrollConfigJson()['deductions']['esd'];
        if (! self::isObj($raw)) {
            return $base;
        }
        $type = Js::truthy($raw['type'] ?? null) ? $raw['type'] : 'monthly';
        $amount = Js::numberOr0($raw['amount'] ?? $base['amount']);

        return [
            'enabled' => Js::truthy($raw['enabled'] ?? null),
            'amount' => $amount,
            'type' => ($type === 'one_time' || $type === 'custom') ? $type : 'monthly',
            'totalAmount' => Js::numberOr0($raw['totalAmount'] ?? $amount),
            'deductedToDate' => max(0, Js::numberOr0($raw['deductedToDate'] ?? 0)),
        ];
    }

    /** Merge partial / legacy DB JSON into a complete payroll config. */
    public static function normalizePayrollConfig(mixed $raw): array
    {
        $base = self::defaultPayrollConfigJson();
        if (! self::isObj($raw) || $raw === []) {
            // JS: `!raw` is false for {} — an empty object still goes through the merge below,
            // which yields exactly the defaults, so returning base is equivalent.
            return $base;
        }
        $a = is_array($raw['allowances'] ?? null) ? $raw['allowances'] : [];
        $d = is_array($raw['deductions'] ?? null) ? $raw['deductions'] : [];
        $allowances = array_merge($base['allowances'], $a);
        $allowances['custom'] = (is_array($a['custom'] ?? null) && array_is_list($a['custom'])) ? $a['custom'] : [];
        $esiRaw = $d['esi'] ?? null;

        return [
            'allowances' => $allowances,
            'deductions' => [
                'pf' => self::normalizePf($d['pf'] ?? null),
                'tds' => self::normalizeTds($d['tds'] ?? null),
                'esi' => array_merge($base['deductions']['esi'], is_array($esiRaw) ? $esiRaw : []),
                'esd' => self::normalizeEsd($d['esd'] ?? null),
                'professionalTax' => self::normalizePt($d['professionalTax'] ?? null),
                'custom' => (is_array($d['custom'] ?? null) && array_is_list($d['custom'])) ? $d['custom'] : [],
            ],
        ];
    }

    private static function normalizePf(mixed $raw): array
    {
        $base = self::defaultPayrollConfigJson()['deductions']['pf'];
        if (! self::isObj($raw)) {
            return $base;
        }
        $out = array_merge($base, $raw);
        $out['enabled'] = Js::truthy($raw['enabled'] ?? null);
        $out['mode'] = $raw['mode'] ?? 'statutory';

        return $out;
    }

    private static function normalizeTds(mixed $raw): array
    {
        if (! self::isObj($raw)) {
            return ['enabled' => true, 'mode' => 'statutory'];
        }
        $enabled = ! array_key_exists('enabled', $raw) || $raw['enabled'] !== false;
        if (($raw['mode'] ?? null) === 'fixed') {
            return ['enabled' => $enabled, 'mode' => 'fixed', 'value' => $raw['value'] ?? $raw['amount'] ?? 0];
        }

        return ['enabled' => $enabled, 'mode' => 'statutory'];
    }

    private static function normalizePt(mixed $raw): array
    {
        $base = self::defaultPayrollConfigJson()['deductions']['professionalTax'];
        if (! self::isObj($raw)) {
            return $base;
        }
        $amount = Js::numberOr0($raw['amount'] ?? 0);
        $mode = $raw['mode'] ?? null;
        $mode = ($mode === 'fixed' || $mode === 'statutory') ? $mode : ($amount > 0 ? 'fixed' : 'statutory');

        return ['enabled' => $raw['enabled'] ?? $base['enabled'], 'amount' => $amount, 'mode' => $mode];
    }

    /** Per-day salary = gross ÷ calendar days (2dp display rate); positive override wins. */
    public static function calcDailySalary(mixed $grossMonthly, int $calendarDays = 30, mixed $override = null): float
    {
        if ($override !== null && Money::money(Js::m($override))->isGreaterThan(0)) {
            return self::roundMoney($override);
        }
        if ($calendarDays <= 0) {
            return 0.0;
        }

        return self::roundMoney(Money::div(Js::m($grossMonthly), $calendarDays));
    }

    /** gross × days ÷ calendarDays in full precision, rounded HALF_UP to 2dp once (LOP / proration). */
    public static function calcProratedAmount(mixed $grossMonthly, int|float $days, int $calendarDays): float
    {
        if ($calendarDays <= 0) {
            return 0.0;
        }

        return self::roundMoney(Money::div(Money::mul(Js::m($grossMonthly), $days), $calendarDays));
    }

    private static function calcToggleDeduction(mixed $base, ?array $item): float
    {
        if (! $item || ! Js::truthy($item['enabled'] ?? null)) {
            return 0.0;
        }
        if (($item['mode'] ?? null) === 'percent') {
            return self::roundMoney(Money::percentOf(Js::m($base), Js::m($item['value'] ?? 0)));
        }

        return self::roundMoney($item['value'] ?? $item['amount'] ?? 0);
    }

    /** Built-in rules for the current FY, new regime, steady state (month = April). */
    public static function defaultStatutoryContext(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now(config('app.business_timezone', 'Asia/Kolkata'));
        $fy = Common::financialYearOf($now->year, $now->month);

        return ['rules' => Defaults::rules($fy), 'year' => (int) substr($fy, 0, 4), 'month' => 4, 'taxRegime' => 'NEW'];
    }

    /** Estimated monthly TDS for a monthly taxable gross (annualised, new regime by default). */
    public static function calcEstimatedMonthlyTds(mixed $monthlyGross, ?array $ctx = null): float
    {
        $ctx ??= self::defaultStatutoryContext();

        return self::roundMoney(IncomeTax::computeMonthlyTds([
            'regime' => $ctx['taxRegime'] ?? 'NEW',
            'rules' => $ctx['rules'],
            'month' => $ctx['month'],
            'monthlyTaxableGross' => Money::nonNegative(Js::m($monthlyGross)),
            'declaredDeductions' => $ctx['declaredDeductions'] ?? null,
        ])['monthlyTds']);
    }

    /** @deprecated old name of calcEstimatedMonthlyTds. */
    public static function calcMandatoryTds(mixed $applicableMonthlySalary): float
    {
        return self::calcEstimatedMonthlyTds($applicableMonthlySalary);
    }

    /**
     * This month's ESD deduction without mutating deductedToDate.
     *
     * @return array{amount:float,remainingBalance:float,deductedToDate:float,type:string}
     */
    public static function calcEsdForMonth(mixed $esdInput): array
    {
        $esd = self::normalizeEsd($esdInput);
        $deducted = Money::nonNegative(Js::m($esd['deductedToDate'] ?? 0));
        $total = Money::nonNegative(Js::m($esd['totalAmount'] ?? $esd['amount'] ?? 0));
        $esdAmount = Money::money(Js::m($esd['amount']));
        $type = $esd['type'] ?? 'monthly';

        if (! $esd['enabled']) {
            return [
                'amount' => 0.0,
                'remainingBalance' => self::roundMoney(Money::nonNegative($total->minus($deducted))),
                'deductedToDate' => self::roundMoney($deducted),
                'type' => $type,
            ];
        }

        if ($type === 'one_time') {
            $target = $total->isGreaterThan(0) ? $total : $esdAmount;
            if ($deducted->isGreaterThanOrEqualTo($target) && $target->isGreaterThan(0)) {
                return ['amount' => 0.0, 'remainingBalance' => 0.0, 'deductedToDate' => self::roundMoney($deducted), 'type' => $type];
            }
            $amount = Money::round2($target->isGreaterThan(0) ? $target : $esdAmount);

            return [
                'amount' => self::roundMoney($amount),
                'remainingBalance' => 0.0,
                'deductedToDate' => self::roundMoney(Money::add($deducted, $amount)),
                'type' => $type,
            ];
        }

        if ($type === 'custom') {
            $rem = $total->isGreaterThan(0) ? Money::nonNegative(Money::sub($total, $deducted)) : $esdAmount;
            $amount = Money::round2(Money::min($esdAmount, $rem->isGreaterThan(0) ? $rem : $esdAmount));
            $next = Money::add($deducted, $amount);

            return [
                'amount' => self::roundMoney($amount),
                'remainingBalance' => $total->isGreaterThan(0) ? self::roundMoney(Money::nonNegative(Money::sub($total, $next))) : 0.0,
                'deductedToDate' => self::roundMoney($next),
                'type' => $type,
            ];
        }

        $amount = Money::round2($esdAmount);
        $next = Money::add($deducted, $amount);

        return [
            'amount' => self::roundMoney($amount),
            'remainingBalance' => $total->isGreaterThan(0) ? self::roundMoney(Money::nonNegative(Money::sub($total, $next))) : 0.0,
            'deductedToDate' => self::roundMoney($next),
            'type' => 'monthly',
        ];
    }

    private static function modeOf(?array $item): string
    {
        if (! $item || ! Js::truthy($item['enabled'] ?? null)) {
            return 'off';
        }

        return $item['mode'] ?? 'statutory';
    }

    /**
     * Payroll preview / statutory calculation for one employee-month (calcPayrollPreview).
     * PF, ESI, TDS, PT each follow the employee toggle: off → 0; fixed / percent → manual override;
     * statutory → the rule-table engine.
     */
    public static function calcPayrollPreview(mixed $grossMonthly, mixed $configInput, ?array $ctx = null): array
    {
        $config = self::normalizePayrollConfig($configInput);
        $ctx ??= self::defaultStatutoryContext();
        $rules = $ctx['rules'];
        $regime = $ctx['taxRegime'] ?? 'NEW';
        $a = $config['allowances'];
        $d = $config['deductions'];
        $r2 = fn ($v) => Money::round2(Js::m($v));

        $totalAllowances = Money::add(
            $r2($a['basic'] ?? null), $r2($a['hra'] ?? null), $r2($a['medical'] ?? null), $r2($a['travel'] ?? null),
            $r2($a['internet'] ?? null), $r2($a['overtime'] ?? null), $r2($a['bonus'] ?? null), $r2($a['incentive'] ?? null),
            $r2($a['special'] ?? null),
            Money::sumBy($a['custom'] ?? [], fn ($c) => $r2(is_array($c) ? ($c['amount'] ?? null) : null)),
        );

        $gross = $r2($grossMonthly);
        $grossWithAllowances = Money::add($gross, $totalAllowances);
        $statGross = Money::round2(Money::nonNegative(array_key_exists('monthlyGross', $ctx) && $ctx['monthlyGross'] !== null ? Js::m($ctx['monthlyGross']) : $grossWithAllowances));
        $pfWageInput = (array_key_exists('pfWage', $ctx) && $ctx['pfWage'] !== null)
            ? Js::m($ctx['pfWage'])
            : (Money::money(Js::m($a['basic'] ?? null))->isGreaterThan(0) ? Js::m($a['basic']) : $gross);
        $zero = BigDecimal::zero();

        $modes = [
            'pf' => self::modeOf($d['pf']),
            'esi' => self::modeOf($d['esi']),
            'tds' => self::modeOf($d['tds']),
            'pt' => self::modeOf($d['professionalTax']),
        ];

        $pf = $zero;
        $employerPfEps = $zero;
        $employerPfEpf = $zero;
        $pfDetail = null;
        if ($modes['pf'] === 'statutory') {
            $res = Contributions::computePf($pfWageInput, $rules);
            $pf = $res['employee'];
            $employerPfEps = $res['employerEps'];
            $employerPfEpf = $res['employerEpf'];
            $pfDetail = [
                'actualWage' => self::roundMoney($res['actualWage']),
                'pfWage' => self::roundMoney($res['pfWage']),
                'employee' => self::roundMoney($res['employee']),
                'employerEps' => self::roundMoney($res['employerEps']),
                'employerEpf' => self::roundMoney($res['employerEpf']),
            ];
        } elseif ($modes['pf'] !== 'off') {
            $pf = Money::money(self::calcToggleDeduction($gross, $d['pf']));
        }

        $esi = $zero;
        $employerEsi = $zero;
        $esiDetail = null;
        if ($modes['esi'] === 'statutory') {
            $res = Contributions::computeEsi($statGross, $rules, $ctx['esiPeriodEligible'] ?? null);
            $esi = $res['employee'];
            $employerEsi = $res['employer'];
            $esiDetail = [
                'applicable' => $res['applicable'],
                'basis' => $res['basis'],
                'employee' => self::roundMoney($res['employee']),
                'employer' => self::roundMoney($res['employer']),
            ];
        } elseif ($modes['esi'] !== 'off') {
            $esi = Money::money(self::calcToggleDeduction($statGross, $d['esi']));
        }

        $professionalTax = $zero;
        $ptDetail = null;
        if ($modes['pt'] === 'statutory') {
            $res = Contributions::computePt($statGross, $ctx['ptState'] ?? null, (int) $ctx['month'], $rules, $ctx['gender'] ?? null);
            $professionalTax = $res['amount'];
            $ptDetail = ['state' => $res['stateCode'], 'amount' => self::roundMoney($res['amount']), 'knownState' => $res['known']];
        } elseif ($modes['pt'] !== 'off') {
            $professionalTax = $r2($d['professionalTax']['amount'] ?? 0);
        }

        $tds = $zero;
        $tdsDetail = null;
        if ($modes['tds'] === 'statutory') {
            $res = IncomeTax::computeMonthlyTds([
                'regime' => $regime,
                'rules' => $rules,
                'month' => (int) $ctx['month'],
                'monthlyTaxableGross' => $statGross,
                'priorTaxableGross' => Js::m($ctx['priorTaxableGross'] ?? null),
                'priorTdsDeducted' => Js::m($ctx['priorTdsDeducted'] ?? null),
                'declaredDeductions' => Js::m($ctx['declaredDeductions'] ?? null),
                'monthlyProfessionalTax' => $professionalTax,
                'priorProfessionalTax' => Js::m($ctx['priorProfessionalTax'] ?? null),
            ]);
            $tds = $res['monthlyTds'];
            $tdsDetail = [
                'projectedAnnualGross' => self::roundMoney($res['projectedAnnualGross']),
                'taxableIncome' => self::roundMoney($res['annualTax']['taxableIncome']),
                'annualTax' => self::roundMoney($res['annualTax']['totalTax']),
                'slabTax' => self::roundMoney($res['annualTax']['slabTax']),
                'rebate' => self::roundMoney($res['annualTax']['rebate']),
                'surcharge' => self::roundMoney($res['annualTax']['surcharge']),
                'cess' => self::roundMoney($res['annualTax']['cess']),
                'priorTdsDeducted' => self::roundMoney($res['priorTdsDeducted']),
                'monthsRemaining' => $res['monthsRemaining'],
                'monthlyTds' => self::roundMoney($res['monthlyTds']),
            ];
        } elseif ($modes['tds'] !== 'off') {
            $tds = Money::money(self::calcToggleDeduction($statGross, $d['tds']));
        }

        $esdCalc = self::calcEsdForMonth($d['esd']);
        $esd = Money::money($esdCalc['amount']);
        $otherDeductions = Money::sumBy($d['custom'] ?? [], fn ($c) => $r2(is_array($c) ? ($c['amount'] ?? null) : null));

        $totalDeductions = Money::add($pf, $esi, $tds, $esd, $professionalTax, $otherDeductions);
        if ($totalDeductions->isGreaterThan($grossWithAllowances)) {
            $totalDeductions = $grossWithAllowances;
        }
        $netSalary = self::roundMoney(Money::nonNegative(Money::sub($grossWithAllowances, $totalDeductions)));

        return [
            'grossSalary' => self::roundMoney($gross),
            'totalAllowances' => self::roundMoney($totalAllowances),
            'pf' => self::roundMoney($pf),
            'tds' => self::roundMoney($tds),
            'esi' => self::roundMoney($esi),
            'esd' => self::roundMoney($esd),
            'professionalTax' => self::roundMoney($professionalTax),
            'otherDeductions' => self::roundMoney($otherDeductions),
            'totalDeductions' => self::roundMoney($totalDeductions),
            'netSalary' => $netSalary,
            'esdRemainingBalance' => $esdCalc['remainingBalance'],
            'esdDeductedToDate' => self::roundMoney(Money::nonNegative(Js::m($d['esd']['deductedToDate'] ?? 0))),
            'employerPfEps' => self::roundMoney($employerPfEps),
            'employerPfEpf' => self::roundMoney($employerPfEpf),
            'employerEsi' => self::roundMoney($employerEsi),
            'statutory' => [
                'financialYear' => $rules['financialYear'],
                'verifyWithCA' => $rules['verifyWithCA'],
                'taxRegime' => $regime,
                'monthlyGross' => self::roundMoney($statGross),
                'modes' => $modes,
                'pf' => $pfDetail,
                'esi' => $esiDetail,
                'pt' => $ptDetail,
                'tds' => $tdsDetail,
            ],
        ];
    }

    /** Final net payable for an attendance month (gross-based settlement). */
    public static function calcMonthNetPayable(array $in): float
    {
        $nn = fn ($v) => Money::round2(Money::nonNegative(Js::m($v)));
        $gross = $nn($in['grossMonthly'] ?? 0);
        $ot = $nn($in['overtimeEarnings'] ?? 0);
        $totalDed = Money::add(
            $nn($in['absentDeduction'] ?? 0), $nn($in['normalHalfDayDeduction'] ?? 0), $nn($in['lateConversionDeduction'] ?? 0),
            $nn($in['pf'] ?? 0), $nn($in['esd'] ?? 0), $nn($in['tds'] ?? 0), $nn($in['otherDeductions'] ?? 0),
        );

        return self::roundMoney(Money::nonNegative(Money::sub(Money::add($gross, $ot), $totalDed)));
    }

    /**
     * Payslip totals: each line rounded HALF_UP to 2dp; gross / deductions are exact sums;
     * net = max(0, gross − deductions).
     *
     * @return array{gross:BigDecimal,totalDeductions:BigDecimal,net:BigDecimal}
     */
    public static function calcPayslipTotals(array $earnings, array $deductions): array
    {
        $gross = Money::sumBy($earnings, fn ($e) => Money::round2(Js::m($e['amount'] ?? null)));
        $totalDeductions = Money::sumBy($deductions, fn ($d) => Money::round2(Js::m($d['amount'] ?? null)));
        $net = Money::nonNegative(Money::sub($gross, $totalDeductions));

        return ['gross' => $gross, 'totalDeductions' => $totalDeductions, 'net' => $net];
    }

    /** EMI = P·r·(1+r)^n / ((1+r)^n − 1), r = annual% ÷ 12 ÷ 100; P ÷ n when interest-free. 2dp. */
    public static function calcEmi(mixed $principal, int|float $annualRatePercent, int|float $tenureMonths): float
    {
        if ($tenureMonths <= 0) {
            return 0.0;
        }
        $p = Money::round2(Js::m($principal));
        $r = Money::div(Money::div(Js::truthy($annualRatePercent) ? $annualRatePercent : 0, 100), 12);
        if ($r->isZero()) {
            return self::roundMoney(Money::div($p, $tenureMonths));
        }
        // decimal.js: pow() result correctly rounded to 20 significant digits.
        $growth = Money::mul(Money::add($r, 1)->power((int) $tenureMonths), 1);

        return self::roundMoney(Money::div(Money::mul(Money::mul($p, $r), $growth), Money::sub($growth, 1)));
    }

    /**
     * Installment amounts; interest-free loans put the paise remainder on the last installment.
     *
     * @return list<BigDecimal>
     */
    public static function buildEmiAmounts(mixed $principal, mixed $emiAmount, int|float $tenureMonths, mixed $interestRate): array
    {
        $n = max(0, (int) floor($tenureMonths));
        $emi = Money::round2(Js::m($emiAmount));
        $interestFree = Money::money(Js::m($interestRate))->isZero();
        $out = [];
        $scheduled = BigDecimal::zero();
        for ($i = 0; $i < $n; $i++) {
            $isLast = $i === $n - 1;
            $amount = ($interestFree && $isLast) ? Money::round2(Money::nonNegative(Money::sub(Js::m($principal), $scheduled))) : $emi;
            $scheduled = Money::add($scheduled, $amount);
            $out[] = $amount;
        }

        return $out;
    }

    /** @return array{amount:float,label:string,color:string} */
    public static function calcDailyEarning(string $status, mixed $dailySalary, array $opts = []): array
    {
        $d = Money::round2(Js::m($dailySalary));
        $amt = fn ($v) => self::roundMoney($v);

        return match ($status) {
            'P', 'WFH', 'OD' => ['amount' => $amt($d), 'label' => 'Present', 'color' => 'green'],
            'A', 'ULOB' => ['amount' => $amt($d->negated()), 'label' => 'Absent', 'color' => 'red'],
            'HD' => ['amount' => $amt(Money::div($d, 2)), 'label' => 'Half Day', 'color' => 'orange'],
            'PL' => ['amount' => $amt($d), 'label' => 'Paid Leave', 'color' => 'blue'],
            'H', 'PH' => [
                'amount' => ($opts['holidayPaid'] ?? null) !== false ? $amt($d) : 0.0,
                'label' => $status === 'PH' ? 'Paid Holiday' : 'Holiday',
                'color' => 'purple',
            ],
            'WO' => ($opts['workedOnWeekOff'] ?? false)
                ? ['amount' => $amt(Money::mul($d, 2)), 'label' => 'Week Off (Worked)', 'color' => 'purple']
                : ['amount' => $amt($d), 'label' => 'Week Off', 'color' => 'purple'],
            'L' => ['amount' => $amt($d), 'label' => 'Late', 'color' => 'green'],
            default => ['amount' => 0.0, 'label' => $status, 'color' => 'gray'],
        };
    }
}
