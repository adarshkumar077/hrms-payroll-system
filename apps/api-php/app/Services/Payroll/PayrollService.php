<?php

namespace App\Services\Payroll;

use App\Services\Ledger\MonthLedger;

use App\Exceptions\ApiException;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeePayrollConfig;
use App\Models\EmployeeSalaryLine;
use App\Models\EmployeeSalaryStructure;
use App\Models\EmployeeTaxOpeningBalance;
use App\Models\EsdLedgerEntry;
use App\Models\LoanAdvance;
use App\Models\LoanEmiSchedule;
use App\Models\LoanRecoveryEntry;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\ReimbursementClaim;
use App\Models\SalaryComponent;
use App\Models\SalaryRevision;
use App\Models\SalaryTemplate;
use App\Models\SalaryTemplateLine;
use App\Services\Payroll\Statutory\Common;
use App\Services\Payroll\Statutory\Prior;
use App\Services\Payroll\Statutory\StatutoryRulesService;
use App\Support\Audit;
use App\Support\AuthUser;
use App\Support\Money;
use App\Support\Settings;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Port of apps/api/src/payroll/payroll.service.ts (salary components / templates / structures,
 * payroll runs: generate → approve (LOCKED) → mark paid, payslips, ESD, loans, reimbursements).
 * Money: App\Support\Money only. Generation and approval are one DB transaction each.
 */
class PayrollService
{
    private const EXPORTABLE = ['APPROVED', 'LOCKED'];

    public function __construct(
        private readonly StatutoryRulesService $statutoryRules,
        private readonly WorkflowBridge $workflow,
    ) {}

    // ------------------------------------------------------------------ helpers

    private static function forbidden(string $message = 'Forbidden'): ApiException
    {
        return new ApiException(403, $message);
    }

    private static function notFound(string $message = 'Not Found'): ApiException
    {
        return new ApiException(404, $message);
    }

    private static function badRequest(string $message): ApiException
    {
        return new ApiException(400, $message);
    }

    private function isFinance(AuthUser $user): bool
    {
        return $user->hasRole('SUPER_ADMIN', 'HR', 'ADMIN');
    }

    /** Node: `(row?.value as T) ?? fallback` — raw JSON value, no coercion. */
    private function setting(string $companyId, string $key, mixed $fallback): mixed
    {
        return Settings::get($companyId, $key) ?? $fallback;
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    /** Pay item {code, name, amount} with the amount rounded HALF_UP to 2dp (JSON number). */
    private static function item(string $code, mixed $name, mixed $amount): array
    {
        $out = ['code' => $code];
        if ($name !== null) {
            $out['name'] = $name; // JSON.stringify drops an undefined name
        }
        $out['amount'] = Money::toNumber(Js::m($amount));

        return $out;
    }

    private static function items(mixed $json): array
    {
        return is_array($json) && array_is_list($json) ? $json : [];
    }

    // ------------------------------------------------------------------ statutory view

    public function statutoryRulesView(string $companyId, ?string $financialYear): array
    {
        return $this->statutoryRules->view($companyId, $financialYear);
    }

    /** Approved / locked payroll earlier in the FY, grouped by employee. */
    private function priorPayrollByEmployee(string $companyId, int $year, int $month): array
    {
        $months = Common::priorMonthsInFy($year, $month);
        if (! $months) {
            return [];
        }
        $rows = DB::table('payroll_lines as l')
            ->join('payroll_runs as r', 'r.id', '=', 'l.payroll_run_id')
            ->where('l.company_id', $companyId)
            ->whereIn('r.status', self::EXPORTABLE)
            ->where(function ($q) use ($months) {
                foreach ($months as $m) {
                    $q->orWhere(fn ($w) => $w->where('r.year', $m['year'])->where('r.month', $m['month']));
                }
            })
            ->select('l.employee_id', 'l.earnings_json', 'l.deductions_json', 'l.gross_earnings', 'l.statutory_json', 'r.year', 'r.month')
            ->get();
        $byEmp = [];
        foreach ($rows as $l) {
            $byEmp[$l->employee_id][] = [
                'year' => (int) $l->year,
                'month' => (int) $l->month,
                'earnings' => self::items(json_decode((string) $l->earnings_json, true)),
                'deductions' => self::items(json_decode((string) $l->deductions_json, true)),
                'grossEarnings' => $l->gross_earnings,
                'statutory' => $l->statutory_json === null ? null : json_decode($l->statutory_json, true),
            ];
        }

        return $byEmp;
    }

    // ------------------------------------------------------------------ components / templates / structures

    public function ensureDefaultComponents(string $companyId)
    {
        $defs = [
            ['BASIC', 'Basic', 'EARNING', false, 1],
            ['HRA', 'HRA', 'EARNING', false, 2],
            ['SPECIAL', 'Special Allowance', 'EARNING', false, 3],
            ['INCENTIVE', 'Attendance Incentive', 'EARNING', false, 4],
            ['REIMB', 'Reimbursement', 'EARNING', false, 5],
            ['PF', 'PF Employee', 'DEDUCTION', true, 10],
            ['PT', 'Professional Tax', 'DEDUCTION', true, 11],
            ['ESD', 'Security Deposit', 'DEDUCTION', false, 12],
            ['LOAN_EMI', 'Loan/Advance EMI', 'DEDUCTION', false, 13],
            ['LOP', 'Loss of Pay', 'DEDUCTION', false, 14],
            ['ASSET_DAMAGE', 'Asset Damage', 'DEDUCTION', false, 15],
        ];
        $now = self::now();
        foreach ($defs as [$code, $name, $type, $statutory, $sort]) {
            $updated = SalaryComponent::where('company_id', $companyId)->where('code', $code)
                ->toBase()->update(['name' => $name, 'updated_at' => $now]);
            if (! $updated) {
                SalaryComponent::create([
                    'company_id' => $companyId, 'code' => $code, 'name' => $name, 'type' => $type,
                    'is_statutory' => $statutory, 'sort_order' => $sort,
                ]);
            }
        }

        return SalaryComponent::where('company_id', $companyId)->where('is_active', true)->orderBy('sort_order')->get();
    }

    public function listComponents(string $companyId)
    {
        return $this->ensureDefaultComponents($companyId);
    }

    public function createComponent(AuthUser $user, array $dto)
    {
        if (! $this->isFinance($user)) {
            throw self::forbidden();
        }
        $c = SalaryComponent::create([
            'company_id' => $user->companyId,
            'code' => $dto['code'],
            'name' => $dto['name'],
            'type' => $dto['type'],
            'is_taxable' => $dto['isTaxable'] ?? true,
            'is_statutory' => $dto['isStatutory'] ?? false,
            'sort_order' => (int) ($dto['sortOrder'] ?? 0),
        ]);

        return $c->fresh();
    }

    public function listTemplates(string $companyId)
    {
        return SalaryTemplate::where('company_id', $companyId)->with('lines.component')->orderBy('code')->get();
    }

    public function createTemplate(AuthUser $user, array $dto)
    {
        if (! $this->isFinance($user)) {
            throw self::forbidden();
        }
        $this->ensureDefaultComponents($user->companyId);

        return DB::transaction(function () use ($user, $dto) {
            $t = SalaryTemplate::create([
                'company_id' => $user->companyId,
                'code' => $dto['code'],
                'name' => $dto['name'],
                'description' => $dto['description'] ?? null,
                'grade' => $dto['grade'] ?? null,
            ]);
            foreach ($dto['lines'] as $l) {
                SalaryTemplateLine::create([
                    'template_id' => $t->id,
                    'component_id' => $l['componentId'],
                    'amount' => Money::toDb(Js::m($l['amount'])),
                    'percent_of_basic' => $l['percentOfBasic'] ?? null,
                ]);
            }

            return SalaryTemplate::with('lines.component')->find($t->id);
        });
    }

    public function assignStructure(AuthUser $user, array $dto)
    {
        if (! $this->isFinance($user)) {
            throw self::forbidden();
        }
        $emp = Employee::where('id', $dto['employeeId'])->where('company_id', $user->companyId)->first();
        if (! $emp) {
            throw self::notFound('Employee not found');
        }
        $prev = EmployeeSalaryStructure::where('employee_id', $dto['employeeId'])->where('is_active', true)
            ->orderByDesc('effective_from')->first();
        $effectiveFrom = CarbonImmutable::parse($dto['effectiveFrom'])->utc()->startOfDay();

        $structure = DB::transaction(function () use ($user, $dto, $prev, $effectiveFrom) {
            if ($prev) {
                $prev->is_active = false;
                $prev->save();
            }
            $created = EmployeeSalaryStructure::create([
                'company_id' => $user->companyId,
                'employee_id' => $dto['employeeId'],
                'effective_from' => $effectiveFrom,
                'ctc_annual' => Money::toDb(Js::m($dto['ctcAnnual'])),
                'notes' => $dto['notes'] ?? null,
            ]);
            foreach ($dto['lines'] as $l) {
                EmployeeSalaryLine::create([
                    'structure_id' => $created->id,
                    'component_id' => $l['componentId'],
                    'amount' => Money::toDb(Js::m($l['amount'])),
                ]);
            }
            $created = EmployeeSalaryStructure::with('lines.component')->find($created->id);
            SalaryRevision::create([
                'company_id' => $user->companyId,
                'employee_id' => $dto['employeeId'],
                'effective_from' => $effectiveFrom,
                'previous_ctc' => $prev?->ctc_annual,
                'new_ctc' => Money::toDb(Js::m($dto['ctcAnnual'])),
                'reason' => $dto['reason'] ?? 'Structure assigned',
                'created_by' => $user->id,
                'snapshot' => $created->lines->map(fn ($l) => [
                    'code' => $l->component->code,
                    'amount' => Money::toNumber($l->amount),
                ])->values()->all(),
            ]);

            return $created;
        });

        Audit::log($user->companyId, 'CREATE', 'EmployeeSalaryStructure', $structure->id, $user->id);

        return $structure;
    }

    public function getStructure(AuthUser $user, string $employeeId)
    {
        if (! $user->hasRole('SUPER_ADMIN', 'HR', 'ADMIN') && $user->employeeId !== $employeeId) {
            throw self::forbidden('You can only view your own salary structure');
        }

        return EmployeeSalaryStructure::where('company_id', $user->companyId)->where('employee_id', $employeeId)
            ->where('is_active', true)->with('lines.component')->orderByDesc('effective_from')->first();
    }

    public function revisions(string $companyId, string $employeeId)
    {
        return SalaryRevision::where('company_id', $companyId)->where('employee_id', $employeeId)
            ->orderByDesc('effective_from')->get();
    }

    // ------------------------------------------------------------------ runs

    public function listRuns(string $companyId): array
    {
        $runs = PayrollRun::where('company_id', $companyId)->withCount('lines')
            ->orderByDesc('year')->orderByDesc('month')->get();

        return $runs->map(function (PayrollRun $r) {
            $count = (int) $r->lines_count;
            unset($r->lines_count);
            $out = $r->toApi();
            $out['_count'] = ['lines' => $count];

            return $out;
        })->all();
    }

    public function getRun(string $companyId, string $id): PayrollRun
    {
        $run = PayrollRun::where('id', $id)->where('company_id', $companyId)
            ->with([
                'lines' => fn ($q) => $q->orderBy('employee_id'),
                'lines.employee' => fn ($q) => $q->select('id', 'employee_code', 'first_name', 'last_name', 'department'),
            ])->first();
        if (! $run) {
            throw self::notFound('Payroll run not found');
        }

        return $run;
    }

    public function generate(AuthUser $user, int $year, int $month): PayrollRun
    {
        if (! $this->isFinance($user)) {
            throw self::forbidden();
        }
        $companyId = $user->companyId;
        $this->ensureDefaultComponents($companyId);

        $existing = PayrollRun::where('company_id', $companyId)->where('year', $year)->where('month', $month)->first();
        if ($existing && in_array($existing->status, ['APPROVED', 'LOCKED'], true)) {
            throw self::badRequest('Payroll already approved/locked for this month');
        }

        $employees = Employee::where('company_id', $companyId)->where('is_active', true)->get();

        $from = sprintf('%04d-%02d-01', $year, $month);
        $workingDaysApprox = PayrollCalculator::calendarDaysInMonth($year, $month);
        $to = sprintf('%04d-%02d-%02d', $year, $month, $workingDaysApprox);

        $esdEnabled = $this->setting($companyId, 'esd.enabled', false);
        $esdAmount = $this->setting($companyId, 'esd.monthly_amount', 0);
        $incentiveAmount = $this->setting($companyId, 'incentive.amount', 0);
        $incentiveRules = [
            'enabled' => Js::truthy($this->setting($companyId, 'incentive.enabled', true)),
            'amount' => Js::number($incentiveAmount),
            'maxLateMarks' => Js::number($this->setting($companyId, 'incentive.max_late_marks', 0)),
            'requireNoHalfDay' => Js::truthy($this->setting($companyId, 'incentive.require_no_half_day', true)),
            'requireNoAbsent' => Js::truthy($this->setting($companyId, 'incentive.require_no_absent', true)),
            'requireNoUlob' => Js::truthy($this->setting($companyId, 'incentive.require_no_ulob', true)),
        ];
        if (is_float($incentiveRules['amount']) && is_nan($incentiveRules['amount'])) {
            $incentiveRules['amount'] = 0;
        }

        $statutoryRules = $this->statutoryRules->getRulesForMonth($companyId, $year, $month)['rules'];
        $priorByEmp = $this->priorPayrollByEmployee($companyId, $year, $month);
        $openingByEmp = EmployeeTaxOpeningBalance::where('company_id', $companyId)
            ->where('financial_year', Common::financialYearOf($year, $month))->get()->keyBy('employee_id');
        $esiPeriodMonths = Common::priorMonthsInEsiPeriod($year, $month);

        $ledgers = [];
        foreach (app(MonthLedger::class)->forCompany($companyId, $year, $month, $employees->pluck('id')->all()) as $l) {
            $ledgers[$l['employee']['id']] = $l;
        }

        $runId = DB::transaction(function () use (
            $companyId, $year, $month, $existing, $employees, $from, $to, $workingDaysApprox,
            $esdEnabled, $esdAmount, $incentiveAmount, $incentiveRules, $statutoryRules, $priorByEmp,
            $openingByEmp, $esiPeriodMonths, $ledgers,
        ) {
            $payroll = $existing ?? PayrollRun::create([
                'company_id' => $companyId, 'year' => $year, 'month' => $month, 'status' => 'DRAFT',
            ]);
            if ($existing) {
                PayrollLine::where('payroll_run_id', $payroll->id)->delete();
            }

            foreach ($employees as $emp) {
                $ledger = $ledgers[$emp->id] ?? null;
                $line = ($ledger && $ledger['netPayable'] !== null)
                    ? $this->lineFromLedger($emp, $ledger, $statutoryRules, $priorByEmp[$emp->id] ?? [], $openingByEmp->get($emp->id), $esiPeriodMonths)
                    : $this->computeLine($emp, $year, $month, $from, $to, $workingDaysApprox, $esdEnabled, $esdAmount,
                    $incentiveAmount, $incentiveRules, $statutoryRules, $priorByEmp[$emp->id] ?? [],
                    $openingByEmp->get($emp->id), $esiPeriodMonths);
                PayrollLine::create(array_merge($line, [
                    'payroll_run_id' => $payroll->id,
                    'company_id' => $companyId,
                    'employee_id' => $emp->id,
                ]));
            }

            $payroll->status = 'REVIEW';
            $payroll->generated_at = self::now();
            $payroll->save();

            return $payroll->id;
        });

        Audit::log($companyId, 'CREATE', 'PayrollRun', $runId, $user->id, ['year' => $year, 'month' => $month]);

        return $this->getRun($companyId, $runId);
    }

    /** One employee-month payroll line (the body of the generate loop). */
    private function computeLine(
        Employee $emp, int $year, int $month, string $from, string $to, int $workingDaysApprox,
        mixed $esdEnabled, mixed $esdAmount, mixed $incentiveAmount, array $incentiveRules, array $statutoryRules,
        array $priorLines, ?EmployeeTaxOpeningBalance $opening, array $esiPeriodMonths,
    ): array {
        $structure = EmployeeSalaryStructure::where('employee_id', $emp->id)->where('is_active', true)
            ->with('lines.component')->first();

        $attendance = AttendanceRecord::where('employee_id', $emp->id)
            ->whereBetween('date', [$from, $to])->get(['status', 'is_late']);
        $presentDays = 0;
        $lopDays = 0;
        foreach ($attendance as $a) {
            if (in_array($a->status, ['P', 'PL', 'WFH', 'OD'], true)) {
                $presentDays += 1;
            } elseif ($a->status === 'HD') {
                $presentDays += 0.5;
            }
        }
        $lopDays = $attendance->filter(fn ($a) => in_array($a->status, ['A', 'ULOB'], true))->count()
            + $attendance->filter(fn ($a) => $a->status === 'HD')->count() * 0.5;

        $earnings = [];
        $deductions = [];

        $payrollCfg = EmployeePayrollConfig::where('employee_id', $emp->id)->first();
        $cfg = $payrollCfg ? PayrollCalculator::normalizePayrollConfig($payrollCfg->config_json) : null;
        if ($payrollCfg && $cfg) {
            $esdThisMonth = PayrollCalculator::calcEsdForMonth($cfg['deductions']['esd'])['amount'];
            if ($esdThisMonth > 0) {
                $deductions[] = ['code' => 'ESD', 'name' => 'Security Deposit', 'amount' => $esdThisMonth];
            }
            foreach ($cfg['deductions']['custom'] ?? [] as $custom) {
                $amt = is_array($custom) ? ($custom['amount'] ?? null) : null;
                if (Money::money(Js::m($amt))->isGreaterThan(0)) {
                    $deductions[] = self::item('CUSTOM', $custom['name'] ?? null, $amt);
                }
            }
            $allowanceCodes = [
                'basic' => ['BASIC', 'Basic'],
                'hra' => ['HRA', 'HRA'],
                'medical' => ['MEDICAL', 'Medical Allowance'],
                'travel' => ['TRAVEL', 'Travel Allowance'],
                'internet' => ['INTERNET', 'Internet Allowance'],
                'overtime' => ['OT', 'Overtime'],
                'bonus' => ['BONUS', 'Bonus'],
                'incentive' => ['INCENTIVE', 'Incentive'],
                'special' => ['SPECIAL', 'Special Allowance'],
            ];
            // Configured monthly gross is a salary line in its own right (allowances on top).
            if (Money::money($payrollCfg->gross_monthly)->isGreaterThan(0)) {
                $earnings[] = self::item('SALARY', 'Salary', Money::round2($payrollCfg->gross_monthly));
            }
            foreach ($allowanceCodes as $key => [$code, $name]) {
                $amt = $cfg['allowances'][$key] ?? null;
                if (Js::isNumber($amt) && $amt > 0) {
                    $earnings[] = self::item($code, $name, $amt);
                }
            }
            foreach ($cfg['allowances']['custom'] ?? [] as $custom) {
                $amt = is_array($custom) ? ($custom['amount'] ?? null) : null;
                if (Money::money(Js::m($amt))->isGreaterThan(0)) {
                    $earnings[] = self::item('CUSTOM_EARN', $custom['name'] ?? null, $amt);
                }
            }
        } elseif ($structure) {
            foreach ($structure->lines as $line) {
                $it = self::item($line->component->code, $line->component->name, $line->amount);
                if ($line->component->type === 'EARNING') {
                    $earnings[] = $it;
                } else {
                    $deductions[] = $it;
                }
            }
        } else {
            $earnings[] = self::item('BASIC', 'Basic', 0);
        }

        // LOP = lopBase × lopDays ÷ calendar days, rounded once; lopBase = Basic, else SALARY.
        $basic = self::firstAmount($earnings, 'BASIC') ?? 0;
        $lopBase = $basic > 0 ? $basic : (self::firstAmount($earnings, 'SALARY') ?? 0);
        if ($lopDays > 0 && $lopBase > 0) {
            $deductions[] = self::item('LOP', 'Loss of Pay', PayrollCalculator::calcProratedAmount($lopBase, $lopDays, $workingDaysApprox));
        }

        // No salary configured → no incentive (rules: pay values are null without a salary; the ledger agrees).
        $hasSalary = Money::sumBy($earnings, fn ($e) => $e['amount'] ?? 0)->isGreaterThan(0);
        if ($hasSalary && Incentive::isEligible(Incentive::tallyMonthAttendance($attendance), $incentiveRules)) {
            $earnings[] = self::item('INCENTIVE', 'Attendance Incentive', $incentiveAmount);
        }

        // ESD company default — only when there is no employee payroll config.
        if (! $payrollCfg && Js::truthy($esdEnabled) && Js::number($esdAmount) > 0) {
            $deductions[] = self::item('ESD', 'Security Deposit', $esdAmount);
        }

        $loanEmi = Money::sum(LoanEmiSchedule::query()
            ->join('loan_advances as la', 'la.id', '=', 'loan_emi_schedules.loan_advance_id')
            ->where('la.employee_id', $emp->id)->where('la.status', 'ACTIVE')
            ->where('loan_emi_schedules.due_year', $year)->where('loan_emi_schedules.due_month', $month)
            ->whereNull('loan_emi_schedules.paid_at')
            ->pluck('loan_emi_schedules.amount')->all());
        if ($loanEmi->isGreaterThan(0)) {
            $deductions[] = self::item('LOAN_EMI', 'Loan/Advance EMI', $loanEmi);
        }

        $damageTotal = Money::sum(DB::table('asset_damage_charges')->where('employee_id', $emp->id)
            ->where('status', 'PENDING')->pluck('amount')->all());
        if ($damageTotal->isGreaterThan(0)) {
            $deductions[] = self::item('ASSET_DAMAGE', 'Asset Damage', $damageTotal);
        }

        $reimbTotal = Money::sum(ReimbursementClaim::where('employee_id', $emp->id)->where('status', 'APPROVED')
            ->whereNull('paid_in_payroll_id')->toBase()->pluck('amount')->all());
        if ($reimbTotal->isGreaterThan(0)) {
            $earnings[] = self::item('REIMB', 'Reimbursement', $reimbTotal);
        }

        // Statutory PF / ESI / TDS / PT for config-based employees.
        $statutory = null;
        if ($payrollCfg && $cfg) {
            $lopAmount = Money::sumBy(array_filter($deductions, fn ($d) => $d['code'] === 'LOP'), fn ($d) => $d['amount']);
            $taxableEarnings = Money::sumBy(array_filter($earnings, fn ($e) => $e['code'] !== 'REIMB'), fn ($e) => $e['amount']);
            // configured gross + allowances (+ incentive) − LOP; taxableEarnings already holds SALARY.
            $monthlyGross = Money::nonNegative(Money::sub($taxableEarnings, $lopAmount));
            $pfWage = $basic > 0
                ? Money::nonNegative(Money::sub($basic, $lopAmount))
                : Money::nonNegative(Money::sub(Money::round2($payrollCfg->gross_monthly), $lopAmount));
            $prior = Prior::applyOpeningBalance(
                Prior::summarize($priorLines, $esiPeriodMonths),
                $opening ? [
                    'taxableGross' => $opening->taxable_gross,
                    'tdsDeducted' => $opening->tds_deducted,
                    'professionalTax' => $opening->professional_tax,
                ] : null,
            );
            $statutory = PayrollCalculator::calcPayrollPreview($payrollCfg->gross_monthly, $cfg, [
                'rules' => $statutoryRules,
                'year' => $year,
                'month' => $month,
                'taxRegime' => $emp->tax_regime,
                'declaredDeductions' => $emp->old_regime_declared_deductions ?? 0,
                'ptState' => $emp->pt_state,
                'gender' => $emp->gender,
                'monthlyGross' => $monthlyGross,
                'pfWage' => $pfWage,
                'priorTaxableGross' => $prior['priorTaxableGross'],
                'priorTdsDeducted' => $prior['priorTdsDeducted'],
                'priorProfessionalTax' => $prior['priorProfessionalTax'],
                'esiPeriodEligible' => $prior['esiPeriodEligible'],
            ]);
            $statutoryItems = [];
            if ($statutory['pf'] > 0) {
                $statutoryItems[] = self::item('PF', 'Provident Fund', $statutory['pf']);
            }
            if ($statutory['esi'] > 0) {
                $statutoryItems[] = self::item('ESI', 'ESI (Employee)', $statutory['esi']);
            }
            if ($statutory['tds'] > 0) {
                $statutoryItems[] = self::item('TDS', 'TDS', $statutory['tds']);
            }
            if ($statutory['professionalTax'] > 0) {
                $statutoryItems[] = self::item('PT', 'Professional Tax', $statutory['professionalTax']);
            }
            array_unshift($deductions, ...$statutoryItems);
        }

        ['gross' => $gross, 'totalDeductions' => $ded, 'net' => $net] = PayrollCalculator::calcPayslipTotals($earnings, $deductions);

        return [
            'earnings_json' => $earnings,
            'deductions_json' => $deductions,
            'gross_earnings' => Money::toDb($gross),
            'total_deductions' => Money::toDb($ded),
            'net_pay' => Money::toDb($net),
            'attendance_days' => $presentDays,
            'lop_days' => $lopDays,
            'employer_pf_eps' => Money::toDb($statutory['employerPfEps'] ?? 0),
            'employer_pf_epf' => Money::toDb($statutory['employerPfEpf'] ?? 0),
            'employer_esi' => Money::toDb($statutory['employerEsi'] ?? 0),
            'statutory_json' => $statutory ? $statutory['statutory'] : null,
        ];
    }

    /**
     * Payroll line straight from the month ledger (docs/ATTENDANCE-PAYROLL-RULES.md), so the payslip,
     * the Excel and the dashboards show the same numbers. The statutory engine only supplies
     * employer contributions and the statutory breakdown.
     */
    private function lineFromLedger(Employee $emp, array $l, array $statutoryRules, array $priorLines, ?EmployeeTaxOpeningBalance $opening, array $esiPeriodMonths): array
    {
        $gross = $l['grossMonthly'];
        $c = $l['counts'];
        $lop = Money::nonNegative(Money::sub($gross, $l['earnings']['base']));

        $earnings = [self::item('SALARY', 'Salary', Money::round2($gross))];
        if ($l['earnings']['incentive'] > 0) {
            $earnings[] = self::item('INCENTIVE', 'Attendance Incentive', $l['earnings']['incentive']);
        }
        foreach ($l['earnings']['extra'] as $x) {
            $earnings[] = self::item($x['code'], $x['name'], $x['amount']);
        }

        $deductions = [];
        $d = $l['deductions'];
        foreach ([['PF', 'Provident Fund', $d['pf']], ['ESI', 'ESI (Employee)', $d['esi']], ['TDS', 'TDS ('.$d['tdsBasis'].')', $d['tds']],
            ['PT', 'Professional Tax', $d['pt']], ['ESD', 'Security Deposit', $d['esd']]] as [$code, $name, $amt]) {
            if ($amt > 0) {
                $deductions[] = self::item($code, $name, $amt);
            }
        }
        if ($lop->isGreaterThan(0)) {
            $parts = array_filter([
                $c['absent'] ? "Absent {$c['absent']}" : null,
                $c['halfDays'] ? "Half day {$c['halfDays']}" : null,
                $c['ulob'] ? "ULOB {$c['ulob']}".($c['ulobPenaltyDays'] ? " (+{$c['ulobPenaltyDays']} penalty)" : '') : null,
                $c['unpaidWeeklyOffs'] + $c['unpaidHolidays'] ? 'Unpaid off '.($c['unpaidWeeklyOffs'] + $c['unpaidHolidays']) : null,
                $c['notCountedDays'] ? "Not employed/not yet {$c['notCountedDays']}" : null,
            ]);
            $deductions[] = self::item('LOP', 'Loss of Pay ('.implode(', ', $parts).')', $lop);
        }
        foreach ($d['other'] as $o) {
            $deductions[] = self::item($o['code'], $o['name'], $o['amount']);
        }

        $rawCfg = EmployeePayrollConfig::where('employee_id', $emp->id)->value('config_json');
        $cfg = PayrollCalculator::normalizePayrollConfig(is_string($rawCfg) ? json_decode($rawCfg, true) : $rawCfg);
        $prior = Prior::applyOpeningBalance(Prior::summarize($priorLines, $esiPeriodMonths), $opening ? [
            'taxableGross' => $opening->taxable_gross, 'tdsDeducted' => $opening->tds_deducted, 'professionalTax' => $opening->professional_tax,
        ] : null);
        $statutory = PayrollCalculator::calcPayrollPreview($gross, $cfg, [
            'rules' => $statutoryRules, 'year' => $l['year'], 'month' => $l['month'], 'taxRegime' => $emp->tax_regime,
            'declaredDeductions' => $emp->old_regime_declared_deductions ?? 0, 'ptState' => $emp->pt_state, 'gender' => $emp->gender,
            'monthlyGross' => Money::add($l['earnings']['base'], $l['earnings']['incentive']), 'pfWage' => $l['earnings']['base'],
            'priorTaxableGross' => $prior['priorTaxableGross'], 'priorTdsDeducted' => $prior['priorTdsDeducted'],
            'priorProfessionalTax' => $prior['priorProfessionalTax'], 'esiPeriodEligible' => $prior['esiPeriodEligible'],
        ]);

        ['gross' => $g, 'totalDeductions' => $ded, 'net' => $net] = PayrollCalculator::calcPayslipTotals($earnings, $deductions);

        $statJson = is_array($statutory['statutory'] ?? null) ? $statutory['statutory'] : [];
        $statJson['ledger'] = [
            'calendarDays' => $l['calendarDays'], 'paidDays' => $l['paidDays'], 'dailySalary' => $l['dailySalary'],
            'counts' => $c, 'earnings' => $l['earnings'], 'incentive' => $l['incentive'], 'tdsBasis' => $d['tdsBasis'],
            'netPayable' => $l['netPayable'],
        ];

        return [
            'earnings_json' => $earnings,
            'deductions_json' => $deductions,
            'gross_earnings' => Money::toDb($g),
            'total_deductions' => Money::toDb($ded),
            'net_pay' => Money::toDb($net),
            'attendance_days' => $l['paidDays'],
            'lop_days' => $l['unpaidDays'],
            'employer_pf_eps' => Money::toDb($statutory['employerPfEps'] ?? 0),
            'employer_pf_epf' => Money::toDb($statutory['employerPfEpf'] ?? 0),
            'employer_esi' => Money::toDb($statutory['employerEsi'] ?? 0),
            'statutory_json' => $statJson,
        ];
    }

    private static function firstAmount(array $items, string $code): int|float|null
    {
        foreach ($items as $i) {
            if (($i['code'] ?? null) === $code) {
                return $i['amount'];
            }
        }

        return null;
    }

    /** JSON item amount as JS would read it (`?.amount ?? 0`). */
    private static function jsonAmount(array $items, string $code): mixed
    {
        foreach ($items as $i) {
            if (is_array($i) && ($i['code'] ?? null) === $code) {
                return $i['amount'] ?? 0;
            }
        }

        return 0;
    }

    public function approve(AuthUser $user, string $runId): PayrollRun
    {
        if (! $this->isFinance($user)) {
            throw self::forbidden();
        }
        $run = $this->getRun($user->companyId, $runId);
        if (in_array($run->status, ['LOCKED', 'APPROVED'], true)) {
            throw self::badRequest('Already approved/locked');
        }
        $year = $run->year;
        $month = $run->month;

        // Never lock a stale run: every ledger-based line must still equal today's attendance ledger.
        $stale = [];
        $ledgerIds = $run->lines->filter(fn ($l) => is_array($l->statutory_json ?? null) && isset($l->statutory_json['ledger']))->pluck('employee_id')->all();
        if ($ledgerIds) {
            $now = [];
            foreach (app(MonthLedger::class)->forCompany($user->companyId, $year, $month, $ledgerIds) as $l) {
                $now[$l['employee']['id']] = $l;
            }
            foreach ($run->lines as $line) {
                $l = $now[$line->employee_id] ?? null;
                if ($l && $l['netPayable'] !== null && ! Money::round2($l['netPayable'])->isEqualTo(Money::round2($line->net_pay))) {
                    $stale[] = $l['employee']['code'];
                }
            }
        }
        if ($stale) {
            throw self::badRequest('Attendance changed after this payroll was generated ('.implode(', ', $stale).'). Regenerate payroll before approving.');
        }

        $interestRate = $this->setting($user->companyId, 'esd.interest_rate_annual', 0);

        DB::transaction(function () use ($run, $user, $year, $month, $interestRate) {
            foreach ($run->lines as $line) {
                $deductions = self::items($line->deductions_json);
                $earnings = self::items($line->earnings_json);

                // Loan EMIs paid + recoveries
                if (Js::number(self::jsonAmount($deductions, 'LOAN_EMI')) > 0) {
                    $loans = LoanAdvance::where('employee_id', $line->employee_id)->where('status', 'ACTIVE')
                        ->with(['emis' => fn ($q) => $q->where('due_year', $year)->where('due_month', $month)->whereNull('paid_at')])
                        ->get();
                    foreach ($loans as $loan) {
                        $recovered = BigDecimal::zero();
                        foreach ($loan->emis as $emi) {
                            LoanEmiSchedule::where('id', $emi->id)->toBase()->update(['paid_at' => self::now()]);
                            $recovered = Money::add($recovered, $emi->amount);
                        }
                        if ($recovered->isGreaterThan(0)) {
                            $outstanding = Money::toDb(Money::nonNegative(Money::sub($loan->outstanding, $recovered)));
                            $loan->outstanding = $outstanding;
                            $loan->status = $outstanding->isLessThanOrEqualTo(0) ? 'CLOSED' : 'ACTIVE';
                            $loan->save();
                            LoanRecoveryEntry::create([
                                'loan_advance_id' => $loan->id,
                                'year' => $year,
                                'month' => $month,
                                'amount' => Money::toDb($recovered),
                                'payroll_run_id' => $run->id,
                                'note' => 'Auto payroll recovery',
                            ]);
                        }
                    }
                }

                // ESD deposit (exactly what this payslip deducted) + monthly interest.
                $esdDeducted = Money::sumBy(array_filter($deductions, fn ($d) => is_array($d) && ($d['code'] ?? null) === 'ESD'), fn ($d) => Js::m($d['amount'] ?? null));
                if ($esdDeducted->isGreaterThan(0)) {
                    $last = EsdLedgerEntry::where('employee_id', $line->employee_id)->orderByDesc('created_at')->first();
                    $deposit = Money::round2($esdDeducted);
                    $bal = Money::add($last?->balance_after, $deposit);
                    $this->esdEntry($user, $line->employee_id, 'DEPOSIT', $deposit, $bal, $year, $month, 'Monthly ESD via payroll');
                    if (Js::number($interestRate) > 0 && $bal->isGreaterThan(0)) {
                        $interest = Money::round2(Money::div(Money::percentOf($bal, Js::m($interestRate)), 12));
                        if ($interest->isGreaterThan(0)) {
                            $bal = Money::add($bal, $interest);
                            $this->esdEntry($user, $line->employee_id, 'INTEREST', $interest, $bal, $year, $month, 'Monthly compounded interest');
                        }
                    }
                }

                if (Js::number(self::jsonAmount($earnings, 'REIMB')) > 0) {
                    ReimbursementClaim::where('employee_id', $line->employee_id)->where('status', 'APPROVED')
                        ->whereNull('paid_in_payroll_id')
                        ->update(['status' => 'PAID', 'paid_in_payroll_id' => $run->id]);
                }

                if (Js::number(self::jsonAmount($deductions, 'ASSET_DAMAGE')) > 0) {
                    DB::table('asset_damage_charges')->where('employee_id', $line->employee_id)->where('status', 'PENDING')
                        ->update(['status' => 'DEDUCTED', 'payroll_run_id' => $run->id, 'updated_at' => self::now()]);
                }
            }

            PayrollRun::where('id', $run->id)->toBase()->update([
                'status' => 'LOCKED',
                'approved_at' => self::now(),
                'approved_by' => $user->id,
                'updated_at' => self::now(),
            ]);
        });

        Audit::log($user->companyId, 'UPDATE', 'PayrollRun', $runId, $user->id, ['event' => 'approved_locked']);

        return $this->getRun($user->companyId, $runId);
    }

    private function esdEntry(AuthUser $user, string $employeeId, string $type, BigDecimal $amount, BigDecimal $balance, int $year, int $month, string $note): void
    {
        EsdLedgerEntry::create([
            'company_id' => $user->companyId,
            'employee_id' => $employeeId,
            'entry_type' => $type,
            'amount' => $amount,
            'balance_after' => Money::toDb($balance),
            'year' => $year,
            'month' => $month,
            'note' => $note,
            'created_by' => $user->id,
        ]);
    }

    // ------------------------------------------------------------------ payslips

    public function myPayslips(AuthUser $user)
    {
        if (! $user->employeeId) {
            throw self::forbidden('No employee profile');
        }

        return PayrollLine::where('employee_id', $user->employeeId)
            ->whereHas('payrollRun', fn ($q) => $q->whereIn('status', self::EXPORTABLE))
            ->with('payrollRun')->orderByDesc('created_at')->get();
    }

    public function myPayslip(AuthUser $user, string $lineId): PayrollLine
    {
        if (! $user->employeeId) {
            throw self::forbidden();
        }
        $line = PayrollLine::where('id', $lineId)->where('employee_id', $user->employeeId)
            ->whereHas('payrollRun', fn ($q) => $q->whereIn('status', self::EXPORTABLE))
            ->with(['payrollRun', 'employee' => fn ($q) => $q->select('id', 'employee_code', 'first_name', 'last_name')])
            ->first();
        if (! $line) {
            throw self::notFound('Payslip not found');
        }
        $line->employee?->makeHidden('id');

        return $line;
    }

    public function markPaid(AuthUser $actor, string $lineId): PayrollLine
    {
        if (! $this->isFinance($actor)) {
            throw self::forbidden();
        }
        $line = PayrollLine::where('id', $lineId)->where('company_id', $actor->companyId)->with('payrollRun')->first();
        if (! $line) {
            throw self::notFound('Payroll line not found');
        }
        if (! in_array($line->payrollRun->status, self::EXPORTABLE, true)) {
            throw self::badRequest('Payroll run must be approved/locked before marking paid');
        }
        if ($line->paid_at) {
            throw self::badRequest('Already marked as paid');
        }
        PayrollLine::where('id', $lineId)->toBase()->update([
            'paid_at' => self::now(),
            'paid_amount' => (string) $line->net_pay,
            'paid_by' => $actor->id,
            'updated_at' => self::now(),
        ]);
        Audit::log($actor->companyId, 'UPDATE', 'PayrollLine', $lineId, $actor->id, [
            'event' => 'marked_paid', 'amount' => Money::toNumber($line->net_pay),
        ]);

        return PayrollLine::find($lineId);
    }

    // ------------------------------------------------------------------ ESD

    public function esdBalance(string $companyId, string $employeeId): array
    {
        $last = EsdLedgerEntry::where('company_id', $companyId)->where('employee_id', $employeeId)->orderByDesc('created_at')->first();
        $ledger = EsdLedgerEntry::where('company_id', $companyId)->where('employee_id', $employeeId)
            ->orderByDesc('created_at')->limit(50)->get();

        return ['balance' => $last?->balance_after ?? 0, 'ledger' => $ledger];
    }

    public function esdSheet(string $companyId): array
    {
        $employees = Employee::where('company_id', $companyId)->where('is_active', true)
            ->orderBy('employee_code')->get(['id', 'employee_code', 'first_name', 'last_name']);
        $rows = [];
        foreach ($employees as $e) {
            $last = EsdLedgerEntry::where('employee_id', $e->id)->orderByDesc('created_at')->first();
            $rows[] = ['employee' => $e, 'balance' => $last?->balance_after ?? 0];
        }

        return $rows;
    }

    // ------------------------------------------------------------------ loans

    public function requestLoan(AuthUser $user, array $dto): LoanAdvance
    {
        if (! $user->employeeId) {
            throw self::forbidden();
        }
        $rate = $dto['interestRate'] ?? 0;
        $principal = Money::toDb(Js::m($dto['amount']));
        $n = $dto['tenureMonths'];
        $emi = Money::toDb(PayrollCalculator::calcEmi($principal, $rate, $n));

        $loan = LoanAdvance::create([
            'company_id' => $user->companyId,
            'employee_id' => $user->employeeId,
            'type' => $dto['type'],
            'amount' => $principal,
            'interest_rate' => $rate,
            'tenure_months' => (int) $n,
            'emi_amount' => $emi,
            'outstanding' => $principal,
            'reason' => $dto['reason'] ?? null,
            'status' => 'PENDING',
        ]);

        $this->workflow->startInstance([
            'companyId' => $user->companyId,
            'type' => $dto['type'] === 'LOAN' ? 'LOAN' : 'ADVANCE',
            'entityType' => 'LoanAdvance',
            'entityId' => $loan->id,
            'requesterId' => $user->employeeId,
            'summary' => $dto['type'].' '.Money::toFixed2($principal),
        ]);

        return $loan->fresh();
    }

    public function myLoans(AuthUser $user)
    {
        if (! $user->employeeId) {
            throw self::forbidden();
        }

        return LoanAdvance::where('employee_id', $user->employeeId)
            ->with(['emis' => fn ($q) => $q->orderBy('installment_no'), 'recoveries'])
            ->orderByDesc('created_at')->get();
    }

    public function loanQueue(string $companyId)
    {
        return LoanAdvance::where('company_id', $companyId)->where('status', 'PENDING')
            ->with(['employee' => fn ($q) => $q->select('id', 'employee_code', 'first_name', 'last_name')])
            ->orderBy('created_at')->get();
    }

    public function reviewLoan(AuthUser $user, string $id, array $dto): LoanAdvance
    {
        if (! $this->isFinance($user)) {
            throw self::forbidden();
        }
        $loan = LoanAdvance::where('id', $id)->where('company_id', $user->companyId)->first();
        if (! $loan) {
            throw self::notFound();
        }
        if ($loan->status !== 'PENDING') {
            throw self::badRequest('Not pending');
        }

        if (($dto['status'] ?? null) === 'REJECTED') {
            $loan->status = 'REJECTED';
            $loan->approved_by = $user->id;
            $loan->approved_at = self::now();
            $loan->save();
            $this->workflow->syncFromLegacy([
                'companyId' => $user->companyId, 'entityType' => 'LoanAdvance', 'entityId' => $id,
                'action' => 'REJECT', 'actorId' => $user->id,
            ]);

            return $loan->fresh();
        }

        $now = self::now();
        // Due months start the month after approval (company calendar).
        $local = CarbonImmutable::now(config('app.business_timezone', 'Asia/Kolkata'))->startOfMonth();
        $amounts = PayrollCalculator::buildEmiAmounts($loan->amount, $loan->emi_amount, $loan->tenure_months, $loan->interest_rate);

        DB::transaction(function () use ($loan, $user, $now, $local, $amounts) {
            $loan->status = 'ACTIVE';
            $loan->approved_by = $user->id;
            $loan->approved_at = $now;
            $loan->started_at = $now;
            $loan->save();
            foreach ($amounts as $i => $amount) {
                $d = $local->addMonthsNoOverflow($i + 1);
                LoanEmiSchedule::create([
                    'loan_advance_id' => $loan->id,
                    'installment_no' => $i + 1,
                    'due_year' => $d->year,
                    'due_month' => $d->month,
                    'amount' => $amount,
                ]);
            }
        });
        $this->workflow->syncFromLegacy([
            'companyId' => $user->companyId, 'entityType' => 'LoanAdvance', 'entityId' => $id,
            'action' => 'APPROVE', 'actorId' => $user->id,
        ]);

        return LoanAdvance::with(['emis' => fn ($q) => $q->orderBy('installment_no')])->find($id);
    }

    public function loanSheet(string $companyId)
    {
        return LoanAdvance::where('company_id', $companyId)->whereIn('status', ['ACTIVE', 'CLOSED'])
            ->with(['employee' => fn ($q) => $q->select('id', 'employee_code', 'first_name', 'last_name')])
            ->orderByDesc('created_at')->get()
            ->each(fn ($l) => $l->employee?->makeHidden('id'));
    }

    // ------------------------------------------------------------------ reimbursements

    public const REIMBURSEMENT_CATEGORIES = ['Travel', 'Petrol', 'Internet', 'Mobile', 'Medical', 'Food', 'Other'];

    public function submitReimbursement(AuthUser $user, array $dto): ReimbursementClaim
    {
        if (! $user->employeeId) {
            throw self::forbidden();
        }
        if (! in_array($dto['category'], self::REIMBURSEMENT_CATEGORIES, true)) {
            throw self::badRequest('Category must be one of: '.implode(', ', self::REIMBURSEMENT_CATEGORIES));
        }
        $claim = ReimbursementClaim::create([
            'company_id' => $user->companyId,
            'employee_id' => $user->employeeId,
            'category' => $dto['category'],
            'amount' => Money::toDb(Js::m($dto['amount'])),
            'description' => $dto['description'] ?? null,
            'receipt_url' => $dto['receiptUrl'] ?? null,
        ]);
        $this->workflow->startInstance([
            'companyId' => $user->companyId,
            'type' => 'EXPENSE',
            'entityType' => 'ReimbursementClaim',
            'entityId' => $claim->id,
            'requesterId' => $user->employeeId,
            'summary' => $dto['category'].' '.Money::toFixed2(Js::m($dto['amount'])),
        ]);

        return $claim->fresh();
    }

    public function myReimbursements(AuthUser $user)
    {
        if (! $user->employeeId) {
            throw self::forbidden();
        }

        return ReimbursementClaim::where('employee_id', $user->employeeId)->orderByDesc('created_at')->get();
    }

    public function reimbursementQueue(string $companyId)
    {
        return ReimbursementClaim::where('company_id', $companyId)->whereIn('status', ['PENDING', 'APPROVED'])
            ->with(['employee' => fn ($q) => $q->select('id', 'employee_code', 'first_name', 'last_name')])
            ->orderBy('created_at')->get()
            ->each(fn ($c) => $c->employee?->makeHidden('id'));
    }

    public function reviewReimbursement(AuthUser $user, string $id, array $dto): ReimbursementClaim
    {
        $isCeo = $user->hasRole('SUPER_ADMIN');
        $isHr = $user->hasRole('HR') || $isCeo;
        if (! $isHr && ! $isCeo) {
            throw self::forbidden();
        }
        $claim = ReimbursementClaim::where('id', $id)->where('company_id', $user->companyId)->first();
        if (! $claim) {
            throw self::notFound();
        }

        if ($dto['status'] === 'REJECTED') {
            $claim->status = 'REJECTED';
            $claim->reject_reason = $dto['rejectReason'] ?? null;
            $claim->save();
            $this->workflow->syncFromLegacy([
                'companyId' => $user->companyId, 'entityType' => 'ReimbursementClaim', 'entityId' => $id,
                'action' => 'REJECT', 'actorId' => $user->id, 'comment' => $dto['rejectReason'] ?? null,
            ]);

            return $claim->fresh();
        }

        // Dual approval: HR then CEO (CEO can do both).
        $now = self::now();
        if ($isHr && ! $claim->hr_approved_at) {
            $claim->hr_approved_at = $now;
            $claim->hr_approved_by = $user->id;
        }
        if ($isCeo) {
            $claim->ceo_approved_at = $now;
            $claim->ceo_approved_by = $user->id;
            if (! $claim->hr_approved_at) {
                $claim->hr_approved_at = $now;
                $claim->hr_approved_by = $user->id;
            }
        }
        $claim->save();
        $next = $claim->fresh();

        $sync = fn () => $this->workflow->syncFromLegacy([
            'companyId' => $user->companyId, 'entityType' => 'ReimbursementClaim', 'entityId' => $id,
            'action' => 'APPROVE', 'actorId' => $user->id,
        ]);
        if ($next->hr_approved_at && $next->ceo_approved_at && $next->status === 'PENDING') {
            $next->status = 'APPROVED';
            $next->save();
            $sync();
            $sync(); // second engine step, if still pending

            return $next->fresh();
        }
        $sync();

        return $next;
    }

    // ------------------------------------------------------------------ payslip PDF (PHP-only addition)

    /** Data for the printable payslip (same content as the web payslip page). */
    public function payslipView(PayrollLine $line): array
    {
        $earnings = self::items($line->earnings_json);
        $deductions = self::items($line->deductions_json);
        $find = fn (string $code) => Money::toNumber(Js::m(self::jsonAmount($deductions, $code)));

        return [
            'period' => sprintf('%04d-%02d', $line->payrollRun->year, $line->payrollRun->month),
            'employeeCode' => $line->employee?->employee_code,
            'firstName' => $line->employee?->first_name,
            'lastName' => $line->employee?->last_name,
            'earnings' => array_map(fn ($e) => ['name' => $e['name'] ?? '', 'amount' => Money::toNumber(Js::m($e['amount'] ?? 0))], $earnings),
            'deductions' => array_map(fn ($d) => ['name' => $d['name'] ?? '', 'amount' => Money::toNumber(Js::m($d['amount'] ?? 0))], $deductions),
            'gross' => Money::toNumber($line->gross_earnings),
            'totalDeductions' => Money::toNumber($line->total_deductions),
            'net' => Money::toNumber($line->net_pay),
            'esd' => $find('ESD'),
            'pf' => $find('PF'),
            'tds' => $find('TDS'),
            'paidAt' => $line->paid_at,
        ];
    }
}
