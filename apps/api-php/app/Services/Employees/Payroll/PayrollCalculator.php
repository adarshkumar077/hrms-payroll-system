<?php

namespace App\Services\Employees\Payroll;

use App\Support\Money;
use Brick\Math\BigDecimal;

/**
 * Port of the parts of apps/api/src/payroll/payroll-calculator.ts used by the employee payroll
 * config endpoints (preview, daily salary, daily earning, config normalisation).
 * Configs are plain assoc arrays (the JSON stored in employee_payroll_configs.config_json).
 */
final class PayrollCalculator
{
    private const ESD_DEFAULT_AMOUNT = 500;

    private static function n(BigDecimal|int|float|string|null $v): float
    {
        return Money::toNumber($v);
    }

    public static function calendarDaysInMonth(int $year, int $month): int
    {
        if ($month < 1 || $month > 12) {
            return 30;
        }

        return (int) gmdate('t', gmmktime(0, 0, 0, $month, 1, $year));
    }

    /** @return array<string,mixed> */
    public static function defaultConfig(): array
    {
        return [
            'allowances' => [
                'basic' => 0, 'hra' => 0, 'medical' => 0, 'travel' => 0, 'internet' => 0, 'overtime' => 0,
                'bonus' => 0, 'incentive' => 0, 'special' => 0, 'custom' => [],
            ],
            'deductions' => [
                'pf' => ['enabled' => false, 'mode' => 'statutory', 'value' => 0],
                'tds' => ['enabled' => true, 'mode' => 'statutory'],
                'esi' => ['enabled' => false, 'mode' => 'statutory'],
                'esd' => [
                    'enabled' => false, 'amount' => self::ESD_DEFAULT_AMOUNT, 'type' => 'monthly',
                    'totalAmount' => self::ESD_DEFAULT_AMOUNT, 'deductedToDate' => 0,
                ],
                'professionalTax' => ['enabled' => true, 'mode' => 'statutory', 'amount' => 0],
                'custom' => [],
            ],
        ];
    }

    private static function num(mixed $v): float|int
    {
        return is_numeric($v) ? $v + 0 : 0;
    }

    /** @return array<string,mixed> */
    private static function normalizeEsd(mixed $raw): array
    {
        $base = self::defaultConfig()['deductions']['esd'];
        if (! is_array($raw)) {
            return $base;
        }
        $type = $raw['type'] ?? 'monthly';
        $type = $type ?: 'monthly';
        $amount = self::num($raw['amount'] ?? $base['amount']);

        return [
            'enabled' => ! empty($raw['enabled']),
            'amount' => $amount,
            'type' => in_array($type, ['one_time', 'custom'], true) ? $type : 'monthly',
            'totalAmount' => self::num($raw['totalAmount'] ?? $amount),
            'deductedToDate' => max(0, self::num($raw['deductedToDate'] ?? 0)),
        ];
    }

    /** Merge partial/legacy DB JSON into a complete payroll config. @return array<string,mixed> */
    public static function normalizeConfig(mixed $raw): array
    {
        $base = self::defaultConfig();
        if (! is_array($raw)) {
            return $base;
        }
        $a = is_array($raw['allowances'] ?? null) ? $raw['allowances'] : [];
        $d = is_array($raw['deductions'] ?? null) ? $raw['deductions'] : [];

        return [
            'allowances' => array_merge($base['allowances'], $a, [
                'custom' => isset($a['custom']) && is_array($a['custom']) && array_is_list($a['custom']) ? $a['custom'] : [],
            ]),
            'deductions' => [
                'pf' => self::normalizePf($d['pf'] ?? null),
                'tds' => self::normalizeTds($d['tds'] ?? null),
                'esi' => array_merge($base['deductions']['esi'], is_array($d['esi'] ?? null) ? $d['esi'] : []),
                'esd' => self::normalizeEsd($d['esd'] ?? null),
                'professionalTax' => self::normalizePt($d['professionalTax'] ?? null),
                'custom' => isset($d['custom']) && is_array($d['custom']) && array_is_list($d['custom']) ? $d['custom'] : [],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private static function normalizePf(mixed $raw): array
    {
        $base = self::defaultConfig()['deductions']['pf'];
        if (! is_array($raw)) {
            return $base;
        }

        return array_merge($base, $raw, ['enabled' => ! empty($raw['enabled']), 'mode' => $raw['mode'] ?? 'statutory']);
    }

    /** @return array<string,mixed> */
    private static function normalizeTds(mixed $raw): array
    {
        if (! is_array($raw)) {
            return ['enabled' => true, 'mode' => 'statutory'];
        }
        if (($raw['mode'] ?? null) === 'fixed') {
            return ['enabled' => ($raw['enabled'] ?? true) !== false, 'mode' => 'fixed', 'value' => $raw['value'] ?? $raw['amount'] ?? 0];
        }

        return ['enabled' => ($raw['enabled'] ?? true) !== false, 'mode' => 'statutory'];
    }

    /** @return array<string,mixed> */
    private static function normalizePt(mixed $raw): array
    {
        $base = self::defaultConfig()['deductions']['professionalTax'];
        if (! is_array($raw)) {
            return $base;
        }
        $amount = self::num($raw['amount'] ?? 0);
        $mode = in_array($raw['mode'] ?? null, ['fixed', 'statutory'], true) ? $raw['mode'] : ($amount > 0 ? 'fixed' : 'statutory');

        return ['enabled' => $raw['enabled'] ?? $base['enabled'], 'amount' => $amount, 'mode' => $mode];
    }

    /** Monthly gross / actual calendar days of the month (2dp display rate). */
    public static function calcDailySalary(mixed $grossMonthly, int $calendarDays = 30, mixed $override = null): float
    {
        if ($override !== null && Money::money($override)->isGreaterThan(0)) {
            return self::n($override);
        }
        if ($calendarDays <= 0) {
            return 0.0;
        }

        return self::n(Money::div($grossMonthly, $calendarDays));
    }

    private static function calcToggleDeduction(mixed $base, ?array $item): float
    {
        if (empty($item['enabled'])) {
            return 0.0;
        }
        if (($item['mode'] ?? null) === 'percent') {
            return self::n(Money::percentOf($base, $item['value'] ?? 0));
        }

        return self::n($item['value'] ?? $item['amount'] ?? 0);
    }

    /** @return array{amount:float,remainingBalance:float,deductedToDate:float,type:string} */
    public static function calcEsdForMonth(mixed $esdInput): array
    {
        $esd = self::normalizeEsd($esdInput);
        $deducted = Money::nonNegative($esd['deductedToDate'] ?? 0);
        $total = Money::nonNegative($esd['totalAmount'] ?? $esd['amount'] ?? 0);
        $esdAmount = Money::money($esd['amount']);
        $type = $esd['type'] ?? 'monthly';

        if (! $esd['enabled']) {
            return ['amount' => 0.0, 'remainingBalance' => self::n(Money::nonNegative($total->minus($deducted))), 'deductedToDate' => self::n($deducted), 'type' => $type];
        }
        if ($type === 'one_time') {
            $target = $total->isGreaterThan(0) ? $total : $esdAmount;
            if ($deducted->isGreaterThanOrEqualTo($target) && $target->isGreaterThan(0)) {
                return ['amount' => 0.0, 'remainingBalance' => 0.0, 'deductedToDate' => self::n($deducted), 'type' => $type];
            }
            $amount = Money::round2($target->isGreaterThan(0) ? $target : $esdAmount);

            return ['amount' => self::n($amount), 'remainingBalance' => 0.0, 'deductedToDate' => self::n($deducted->plus($amount)), 'type' => $type];
        }
        if ($type === 'custom') {
            $rem = $total->isGreaterThan(0) ? Money::nonNegative($total->minus($deducted)) : $esdAmount;
            $amount = Money::round2(Money::min($esdAmount, $rem->isGreaterThan(0) ? $rem : $esdAmount));
            $next = $deducted->plus($amount);

            return [
                'amount' => self::n($amount),
                'remainingBalance' => $total->isGreaterThan(0) ? self::n(Money::nonNegative($total->minus($next))) : 0.0,
                'deductedToDate' => self::n($next), 'type' => $type,
            ];
        }
        $amount = Money::round2($esdAmount);
        $next = $deducted->plus($amount);

        return [
            'amount' => self::n($amount),
            'remainingBalance' => $total->isGreaterThan(0) ? self::n(Money::nonNegative($total->minus($next))) : 0.0,
            'deductedToDate' => self::n($next), 'type' => 'monthly',
        ];
    }

    private static function modeOf(?array $item): string
    {
        if (empty($item['enabled'])) {
            return 'off';
        }

        return $item['mode'] ?? 'statutory';
    }

    /**
     * Statutory context for a preview: rules for the current FY + the employee's regime/PT state.
     *
     * @return array<string,mixed>
     */
    public static function defaultContext(?string $companyId = null, ?\DateTimeInterface $now = null): array
    {
        $now ??= new \DateTimeImmutable('now');
        $fy = Statutory::financialYearOf((int) $now->format('Y'), (int) $now->format('n'));

        return [
            'rules' => $companyId ? Statutory::rulesFor($companyId, $fy) : Statutory::defaultRules($fy),
            'year' => (int) substr($fy, 0, 4), 'month' => 4, 'taxRegime' => 'NEW',
        ];
    }

    /**
     * Payroll preview / statutory calculation for one employee-month.
     *
     * @param  array<string,mixed>  $config
     * @param  array<string,mixed>|null  $ctx  statutory context (rules, year, month, taxRegime, declaredDeductions, ptState, gender, ...)
     * @return array<string,mixed>
     */
    public static function calcPayrollPreview(mixed $grossMonthly, array $config, ?array $ctx = null): array
    {
        $config = self::normalizeConfig($config);
        $ctx ??= self::defaultContext();
        $rules = $ctx['rules'];
        $regime = $ctx['taxRegime'] ?? 'NEW';
        $a = $config['allowances'];
        $d = $config['deductions'];
        $r2 = fn ($v) => Money::round2($v);

        $totalAllowances = Money::add(
            $r2($a['basic'] ?? 0), $r2($a['hra'] ?? 0), $r2($a['medical'] ?? 0), $r2($a['travel'] ?? 0), $r2($a['internet'] ?? 0),
            $r2($a['overtime'] ?? 0), $r2($a['bonus'] ?? 0), $r2($a['incentive'] ?? 0), $r2($a['special'] ?? 0),
            Money::sumBy($a['custom'] ?? [], fn ($c) => $r2($c['amount'] ?? 0)),
        );

        $gross = $r2($grossMonthly);
        $grossWithAllowances = $gross->plus($totalAllowances);
        $statGross = $r2(Money::nonNegative($ctx['monthlyGross'] ?? $grossWithAllowances));
        $pfWageInput = $ctx['pfWage'] ?? (Money::money($a['basic'] ?? 0)->isGreaterThan(0) ? $a['basic'] : $gross);
        $zero = BigDecimal::zero();

        $modes = [
            'pf' => self::modeOf($d['pf']), 'esi' => self::modeOf($d['esi']),
            'tds' => self::modeOf($d['tds']), 'pt' => self::modeOf($d['professionalTax']),
        ];

        $pf = $zero;
        $employerPfEps = $zero;
        $employerPfEpf = $zero;
        $pfDetail = null;
        if ($modes['pf'] === 'statutory') {
            $res = Statutory::computePf($pfWageInput, $rules);
            $pf = $res['employee'];
            $employerPfEps = $res['employerEps'];
            $employerPfEpf = $res['employerEpf'];
            $pfDetail = [
                'actualWage' => self::n($res['actualWage']), 'pfWage' => self::n($res['pfWage']), 'employee' => self::n($res['employee']),
                'employerEps' => self::n($res['employerEps']), 'employerEpf' => self::n($res['employerEpf']),
            ];
        } elseif ($modes['pf'] !== 'off') {
            $pf = Money::money(self::calcToggleDeduction($gross, $d['pf']));
        }

        $esi = $zero;
        $employerEsi = $zero;
        $esiDetail = null;
        if ($modes['esi'] === 'statutory') {
            $res = Statutory::computeEsi($statGross, $rules, $ctx['esiPeriodEligible'] ?? null);
            $esi = $res['employee'];
            $employerEsi = $res['employer'];
            $esiDetail = ['applicable' => $res['applicable'], 'basis' => $res['basis'], 'employee' => self::n($res['employee']), 'employer' => self::n($res['employer'])];
        } elseif ($modes['esi'] !== 'off') {
            $esi = Money::money(self::calcToggleDeduction($statGross, $d['esi']));
        }

        $professionalTax = $zero;
        $ptDetail = null;
        if ($modes['pt'] === 'statutory') {
            $res = Statutory::computePt($statGross, $ctx['ptState'] ?? null, $ctx['month'], $rules, $ctx['gender'] ?? null);
            $professionalTax = $res['amount'];
            $ptDetail = ['state' => $res['stateCode'], 'amount' => self::n($res['amount']), 'knownState' => $res['known']];
        } elseif ($modes['pt'] !== 'off') {
            $professionalTax = $r2($d['professionalTax']['amount'] ?? 0);
        }

        $tds = $zero;
        $tdsDetail = null;
        if ($modes['tds'] === 'statutory') {
            $res = Statutory::computeMonthlyTds(
                $regime, $rules, $ctx['month'], $statGross, $ctx['priorTaxableGross'] ?? null, $ctx['priorTdsDeducted'] ?? null,
                $ctx['declaredDeductions'] ?? null, $professionalTax, $ctx['priorProfessionalTax'] ?? null,
            );
            $tds = $res['monthlyTds'];
            $at = $res['annualTax'];
            $tdsDetail = [
                'projectedAnnualGross' => self::n($res['projectedAnnualGross']), 'taxableIncome' => self::n($at['taxableIncome']),
                'annualTax' => self::n($at['totalTax']), 'slabTax' => self::n($at['slabTax']), 'rebate' => self::n($at['rebate']),
                'surcharge' => self::n($at['surcharge']), 'cess' => self::n($at['cess']),
                'priorTdsDeducted' => self::n($res['priorTdsDeducted']), 'monthsRemaining' => $res['monthsRemaining'],
                'monthlyTds' => self::n($res['monthlyTds']),
            ];
        } elseif ($modes['tds'] !== 'off') {
            $tds = Money::money(self::calcToggleDeduction($statGross, $d['tds']));
        }

        $esdCalc = self::calcEsdForMonth($d['esd']);
        $esd = Money::money($esdCalc['amount']);
        $other = Money::sumBy($d['custom'] ?? [], fn ($c) => $r2($c['amount'] ?? 0));

        $totalDeductions = Money::add($pf, $esi, $tds, $esd, $professionalTax, $other);
        if ($totalDeductions->isGreaterThan($grossWithAllowances)) {
            $totalDeductions = $grossWithAllowances;
        }
        $net = self::n(Money::nonNegative($grossWithAllowances->minus($totalDeductions)));

        return [
            'grossSalary' => self::n($gross),
            'totalAllowances' => self::n($totalAllowances),
            'pf' => self::n($pf), 'tds' => self::n($tds), 'esi' => self::n($esi), 'esd' => self::n($esd),
            'professionalTax' => self::n($professionalTax), 'otherDeductions' => self::n($other),
            'totalDeductions' => self::n($totalDeductions), 'netSalary' => $net,
            'esdRemainingBalance' => $esdCalc['remainingBalance'],
            'esdDeductedToDate' => self::n(Money::nonNegative($d['esd']['deductedToDate'] ?? 0)),
            'employerPfEps' => self::n($employerPfEps), 'employerPfEpf' => self::n($employerPfEpf), 'employerEsi' => self::n($employerEsi),
            'statutory' => [
                'financialYear' => $rules['financialYear'], 'verifyWithCA' => $rules['verifyWithCA'], 'taxRegime' => $regime,
                'monthlyGross' => self::n($statGross), 'modes' => $modes,
                'pf' => $pfDetail, 'esi' => $esiDetail, 'pt' => $ptDetail, 'tds' => $tdsDetail,
            ],
        ];
    }

    /** @return array{amount:float,label:string,color:string} */
    public static function calcDailyEarning(string $status, mixed $dailySalary, ?bool $workedOnWeekOff = null, ?bool $holidayPaid = null): array
    {
        $d = Money::round2($dailySalary);
        $amt = fn ($v) => self::n($v);

        return match ($status) {
            'P', 'WFH', 'OD' => ['amount' => $amt($d), 'label' => 'Present', 'color' => 'green'],
            'A', 'ULOB' => ['amount' => $amt($d->negated()), 'label' => 'Absent', 'color' => 'red'],
            'HD' => ['amount' => $amt(Money::div($d, 2)), 'label' => 'Half Day', 'color' => 'orange'],
            'PL' => ['amount' => $amt($d), 'label' => 'Paid Leave', 'color' => 'blue'],
            'H', 'PH' => ['amount' => $holidayPaid !== false ? $amt($d) : 0.0, 'label' => $status === 'PH' ? 'Paid Holiday' : 'Holiday', 'color' => 'purple'],
            'WO' => $workedOnWeekOff
                ? ['amount' => $amt(Money::mul($d, 2)), 'label' => 'Week Off (Worked)', 'color' => 'purple']
                : ['amount' => $amt($d), 'label' => 'Week Off', 'color' => 'purple'],
            'L' => ['amount' => $amt($d), 'label' => 'Late', 'color' => 'green'],
            default => ['amount' => 0.0, 'label' => $status, 'color' => 'gray'],
        };
    }
}
