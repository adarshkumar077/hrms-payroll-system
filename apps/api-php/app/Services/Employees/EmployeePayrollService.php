<?php

namespace App\Services\Employees;

use App\Exceptions\ApiException;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeePayrollConfig;
use App\Models\PayrollLine;
use App\Services\Employees\Payroll\PayrollCalculator as Calc;
use App\Services\Employees\Payroll\Statutory;
use App\Support\AuthUser;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Port of apps/api/src/employees/employee-payroll.service.ts. */
final class EmployeePayrollService
{
    /** SUPER_ADMIN, HR and ADMIN (Node's isHrOrCeo here includes ADMIN). */
    private function privileged(AuthUser $user): bool
    {
        return $user->hasRole('SUPER_ADMIN', 'HR', 'ADMIN');
    }

    private function assertEmployee(string $companyId, string $employeeId): Employee
    {
        $emp = Employee::where('id', $employeeId)->where('company_id', $companyId)->first();
        if (! $emp) {
            throw new ApiException(404, 'Employee not found');
        }

        return $emp;
    }

    /**
     * Steady-state statutory context for previews: current FY rules for the company and the
     * employee's regime / PT state, treated as a full year (monthly TDS = annual tax / 12).
     *
     * @param  array<string,mixed>  $overrides  taxRegime, oldRegimeDeclaredDeductions, ptState
     * @return array<string,mixed>
     */
    private function previewContext(string $companyId, Employee $emp, array $overrides = []): array
    {
        $now = CarbonImmutable::now();
        $fy = Statutory::financialYearOf((int) $now->format('Y'), (int) $now->format('n'));
        $rules = Statutory::rulesFor($companyId, $fy);
        $merged = array_merge([
            'taxRegime' => $emp->tax_regime, 'oldRegimeDeclaredDeductions' => $emp->old_regime_declared_deductions,
            'ptState' => $emp->pt_state, 'gender' => $emp->gender,
        ], $overrides);

        return [
            'rules' => $rules,
            'year' => (int) substr($fy, 0, 4),
            'month' => 4,
            'taxRegime' => $merged['taxRegime'] ?? 'NEW',
            'declaredDeductions' => $merged['oldRegimeDeclaredDeductions'] ?? 0,
            'ptState' => $merged['ptState'] ?? null,
            'gender' => $merged['gender'] ?? null,
        ];
    }

    /** @param array<string,mixed> $dto @return array<string,mixed> */
    private function taxFieldsFromDto(array $dto): array
    {
        $out = [];
        if (! empty($dto['taxRegime'])) {
            $out['taxRegime'] = $dto['taxRegime'] === 'OLD' ? 'OLD' : 'NEW';
        }
        if (isset($dto['oldRegimeDeclaredDeductions'])) {
            $out['oldRegimeDeclaredDeductions'] = Money::toDb($dto['oldRegimeDeclaredDeductions']);
        }
        if (! empty($dto['ptState'])) {
            $out['ptState'] = $dto['ptState'] === 'NONE' ? null : $dto['ptState'];
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private function taxView(Employee $emp): array
    {
        return [
            'taxRegime' => $emp->tax_regime,
            'oldRegimeDeclaredDeductions' => $emp->old_regime_declared_deductions,
            'ptState' => $emp->pt_state ?? 'NONE',
        ];
    }

    /** @param array<string,mixed> $dto @return array<string,mixed> */
    private function mergeConfigJson(array $dto): array
    {
        $base = Calc::defaultConfig();
        $d = $dto['deductions'];
        $pfEnabled = $d['pf']['enabled'] ?? false;
        $pfMode = $d['pf']['mode'] ?? 'statutory';
        $esdEnabled = $d['esd']['enabled'] ?? false;
        $esdTypeRaw = $d['esd']['type'] ?? null;
        $esdType = in_array($esdTypeRaw, ['one_time', 'custom'], true) ? $esdTypeRaw : 'monthly';
        $esdAmount = $d['esd']['amount'] ?? $d['esd']['value'] ?? ($esdEnabled ? 500 : $base['deductions']['esd']['amount']);
        $allowances = $dto['allowances'];

        return [
            'allowances' => array_merge($base['allowances'], $allowances, ['custom' => $allowances['custom'] ?? []]),
            'deductions' => [
                'pf' => [
                    'enabled' => $pfEnabled, 'mode' => $pfMode,
                    'value' => $d['pf']['value'] ?? $d['pf']['amount'] ?? $base['deductions']['pf']['value'],
                ],
                'tds' => ($d['tds']['mode'] ?? null) === 'fixed'
                    ? ['enabled' => ($d['tds']['enabled'] ?? true) !== false, 'mode' => 'fixed', 'value' => $d['tds']['value'] ?? $d['tds']['amount'] ?? 0]
                    : ['enabled' => ($d['tds']['enabled'] ?? true) !== false, 'mode' => 'statutory'],
                'esi' => ($d['esi']['mode'] ?? null) === 'fixed'
                    ? ['enabled' => (bool) ($d['esi']['enabled'] ?? false), 'mode' => 'fixed', 'value' => $d['esi']['value'] ?? $d['esi']['amount'] ?? 0]
                    : ['enabled' => (bool) ($d['esi']['enabled'] ?? false), 'mode' => 'statutory'],
                'esd' => [
                    'enabled' => $esdEnabled, 'amount' => $esdAmount, 'type' => $esdType,
                    'totalAmount' => $d['esd']['totalAmount'] ?? $esdAmount,
                    'deductedToDate' => max(0, $d['esd']['deductedToDate'] ?? 0),
                ],
                'professionalTax' => [
                    'enabled' => $d['professionalTax']['enabled'] ?? $base['deductions']['professionalTax']['enabled'],
                    'mode' => ($d['professionalTax']['mode'] ?? null) === 'fixed' ? 'fixed' : 'statutory',
                    'amount' => $d['professionalTax']['amount'] ?? $d['professionalTax']['value'] ?? 0,
                ],
                'custom' => $d['custom'] ?? [],
            ],
        ];
    }

    /** @return array<string,mixed> */
    public function getConfig(AuthUser $actor, string $employeeId): array
    {
        if (! $this->privileged($actor) && $actor->employeeId !== $employeeId) {
            throw new ApiException(403, 'Forbidden');
        }
        $emp = $this->assertEmployee($actor->companyId, $employeeId);
        $ctx = $this->previewContext($actor->companyId, $emp);
        $row = EmployeePayrollConfig::where('employee_id', $employeeId)->first();
        if (! $row) {
            return $this->taxView($emp) + [
                'employeeId' => $employeeId,
                'grossMonthly' => 0,
                'dailySalary' => null,
                'hourlySalary' => null,
                'salaryType' => 'MONTHLY',
                'effectiveFrom' => gmdate('Y-m-d'),
                'workingDays' => 30,
                'config' => Calc::defaultConfig(),
                'preview' => Calc::calcPayrollPreview(0, Calc::defaultConfig(), $ctx),
            ];
        }
        $config = Calc::normalizeConfig($row->config_json);

        return array_merge($row->toApi(), $this->taxView($emp), [
            'config' => $config,
            'preview' => Calc::calcPayrollPreview($row->gross_monthly, $config, $ctx),
        ]);
    }

    /** Statutory preview for an unsaved config (same body as PUT); nothing is written. @param array<string,mixed> $dto */
    public function previewConfig(AuthUser $actor, string $employeeId, array $dto): array
    {
        if (! $this->privileged($actor)) {
            throw new ApiException(403, 'Forbidden');
        }
        $emp = $this->assertEmployee($actor->companyId, $employeeId);
        $config = $this->mergeConfigJson($dto);
        $ctx = $this->previewContext($actor->companyId, $emp, $this->taxFieldsFromDto($dto));

        return Calc::calcPayrollPreview($dto['grossMonthly'], $config, $ctx);
    }

    /** @param array<string,mixed> $dto @return array<string,mixed> */
    public function upsertConfig(AuthUser $actor, string $employeeId, array $dto): array
    {
        if (! $this->privileged($actor)) {
            throw new ApiException(403, 'Forbidden');
        }
        $emp = $this->assertEmployee($actor->companyId, $employeeId);
        $tax = $this->taxFieldsFromDto($dto);
        if ($tax) {
            if (isset($tax['taxRegime'])) {
                $emp->tax_regime = $tax['taxRegime'];
            }
            if (array_key_exists('oldRegimeDeclaredDeductions', $tax)) {
                $emp->old_regime_declared_deductions = $tax['oldRegimeDeclaredDeductions'];
            }
            if (array_key_exists('ptState', $tax)) {
                $emp->pt_state = $tax['ptState'];
            }
            $emp->save();
            $emp = $emp->refresh();
        }

        $eff = CarbonImmutable::parse($dto['effectiveFrom'], 'UTC')->utc();
        $calendarDays = Calc::calendarDaysInMonth((int) $eff->format('Y'), (int) $eff->format('n'));
        $workingDays = $dto['workingDays'] ?? $calendarDays;
        $config = $this->mergeConfigJson($dto);
        $dailySalary = Calc::calcDailySalary($dto['grossMonthly'], $calendarDays);
        $ctx = $this->previewContext($actor->companyId, $emp);
        $preview = Calc::calcPayrollPreview($dto['grossMonthly'], $config, $ctx);

        $data = [
            'company_id' => $actor->companyId,
            'employee_id' => $employeeId,
            'gross_monthly' => Money::toDb($dto['grossMonthly']),
            'daily_salary' => Money::toDb($dailySalary),
            'hourly_salary' => Money::toDbOrNull($dto['hourlySalary'] ?? null),
            'salary_type' => $dto['salaryType'] ?? 'MONTHLY',
            'effective_from' => $eff->format('Y-m-d'),
            'working_days' => (int) $workingDays,
            'config_json' => $config,
        ];
        $saved = EmployeePayrollConfig::where('employee_id', $employeeId)->first();
        if ($saved) {
            $saved->fill($data)->save();
        } else {
            $saved = EmployeePayrollConfig::create($data);
        }
        $saved = $saved->refresh();

        return array_merge($saved->toApi(), $this->taxView($emp), ['config' => $config, 'preview' => $preview]);
    }

    /** @return array<int,array<string,mixed>> */
    public function payrollHistory(AuthUser $actor, string $employeeId): array
    {
        $privileged = $this->privileged($actor);
        if (! $privileged && $actor->employeeId !== $employeeId) {
            throw new ApiException(403, 'Forbidden');
        }
        $this->assertEmployee($actor->companyId, $employeeId);

        $q = PayrollLine::query()
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_lines.payroll_run_id')
            ->where('payroll_lines.company_id', $actor->companyId)
            ->where('payroll_lines.employee_id', $employeeId)
            ->select('payroll_lines.*', 'payroll_runs.year as run_year', 'payroll_runs.month as run_month', 'payroll_runs.status as run_status')
            ->orderByDesc('payroll_runs.year')->orderByDesc('payroll_runs.month');
        if (! $privileged) {
            // Same rule as myPayslips: employees only see payroll once the run is approved.
            $q->whereIn('payroll_runs.status', ['APPROVED', 'LOCKED']);
        }

        return $q->get()->map(function (PayrollLine $line) {
            $deductions = is_array($line->deductions_json) ? $line->deductions_json : [];
            $find = function (string $code) use ($deductions) {
                foreach ($deductions as $d) {
                    if (($d['code'] ?? null) === $code) {
                        return $d['amount'] ?? 0;
                    }
                }

                return 0;
            };
            $other = Money::sumBy(
                array_filter($deductions, fn ($d) => ! in_array($d['code'] ?? null, ['PF', 'TDS', 'ESI', 'ESD', 'PT', 'LOP', 'LOAN_EMI'], true)),
                fn ($d) => $d['amount'] ?? 0,
            );

            return [
                'id' => $line->id,
                'month' => (int) $line->getAttribute('run_month'),
                'year' => (int) $line->getAttribute('run_year'),
                'status' => $line->getAttribute('run_status'),
                'workingDays' => $line->attendance_days,
                'presentDays' => $line->attendance_days,
                'absentDays' => $line->lop_days,
                'halfDays' => 0,
                'leaveDays' => 0,
                'grossSalary' => $line->gross_earnings,
                'pf' => $find('PF'),
                'tds' => $find('TDS'),
                'esi' => $find('ESI'),
                'deposit' => $find('ESD'),
                'professionalTax' => $find('PT'),
                'otherDeductions' => Money::toNumber($other),
                'totalEarnings' => $line->gross_earnings,
                'totalDeductions' => $line->total_deductions,
                'netSalary' => $line->net_pay,
                'paidAt' => $line->paid_at,
            ];
        })->all();
    }

    /** @return array<string,mixed> */
    public function salaryTracker(AuthUser $actor, string $employeeId, ?int $year = null, ?int $month = null): array
    {
        if (! $this->privileged($actor) && $actor->employeeId !== $employeeId) {
            throw new ApiException(403, 'Forbidden');
        }
        $emp = $this->assertEmployee($actor->companyId, $employeeId);

        $now = CarbonImmutable::now();
        $y = $year ?? (int) $now->format('Y');
        $m = $month ?? (int) $now->format('n');
        $from = CarbonImmutable::create($y, $m, 1, 0, 0, 0, 'UTC');
        $to = $from->endOfMonth()->startOfDay();

        $configRow = EmployeePayrollConfig::where('employee_id', $employeeId)->first();
        $config = Calc::normalizeConfig($configRow?->config_json ?? Calc::defaultConfig());
        $grossMonthly = $configRow?->gross_monthly ?? 0;
        $calendarDays = Calc::calendarDaysInMonth($y, $m);
        $workingDays = $calendarDays;
        $dailySalary = Calc::calcDailySalary($grossMonthly, $calendarDays);

        $attendance = AttendanceRecord::where('employee_id', $employeeId)
            ->whereBetween('date', [$from->format('Y-m-d'), $to->format('Y-m-d')])
            ->orderBy('date')->get();

        $runningTotal = Money::money(0);
        $presentDays = 0;
        $absentDays = 0;
        $halfDays = 0;
        $lateMarks = 0;
        $daily = [];
        foreach ($attendance as $row) {
            $earning = Calc::calcDailyEarning($row->status, $dailySalary);
            if (in_array($row->status, ['P', 'PL', 'WFH', 'OD', 'L'], true)) {
                $presentDays++;
            }
            if (in_array($row->status, ['A', 'ULOB'], true)) {
                $absentDays++;
            }
            if ($row->status === 'HD') {
                $halfDays++;
            }
            if ($row->status === 'L') {
                $lateMarks++;
            }
            $runningTotal = $runningTotal->plus(Money::money($earning['amount']));
            $date = CarbonImmutable::instance($row->date)->utc();
            $daily[] = [
                'date' => $date->format('Y-m-d\T00:00:00.000\Z'),
                'dayName' => $date->format('l'),
                'status' => $row->status,
                'checkIn' => $row->check_in_at,
                'checkOut' => $row->check_out_at,
                'workingHours' => $row->work_minutes ? $row->work_minutes / 60 : null,
                'dailySalary' => $dailySalary,
                'dailyEarning' => $earning['amount'],
                'color' => $earning['color'],
                'runningMonthlyTotal' => Money::toNumber($runningTotal),
                'remarks' => $row->source_note ?? $row->correction_note,
            ];
        }

        $preview = Calc::calcPayrollPreview($grossMonthly, $config, $this->previewContext($actor->companyId, $emp));
        $proRatedGross = $workingDays > 0
            ? Money::toNumber(Money::div(Money::mul($grossMonthly, $presentDays), $workingDays))
            : Money::toNumber($grossMonthly);
        $expectedMonthEnd = Money::toNumber(Money::nonNegative(Money::sub(Money::add($proRatedGross, $preview['totalAllowances']), $preview['totalDeductions'])));
        $count = fn (string $s) => $attendance->where('status', $s)->count();

        return [
            'year' => $y, 'month' => $m, 'workingDays' => $workingDays, 'presentDays' => $presentDays,
            'absentDays' => $absentDays, 'halfDays' => $halfDays, 'lateMarks' => $lateMarks,
            'paidLeaves' => $count('PL'), 'weekOffs' => $count('WO'), 'holidays' => $count('H'),
            'currentGrossEarnings' => $proRatedGross,
            'currentTotalDeductions' => $preview['totalDeductions'],
            'currentNetSalary' => $expectedMonthEnd,
            'attendanceIncentive' => $config['allowances']['incentive'] ?? 0,
            'expectedMonthEndSalary' => $expectedMonthEnd,
            'daily' => $daily,
            'preview' => $preview,
            'config' => $configRow?->toApi(),
        ];
    }
}
