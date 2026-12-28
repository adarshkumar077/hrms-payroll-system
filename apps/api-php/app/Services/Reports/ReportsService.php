<?php

namespace App\Services\Reports;

use App\Exceptions\ApiException;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Port of apps/api/src/reports/reports.service.ts. Reads use the query builder directly
 * (replicates Prisma filters/orderings). Money values are returned as 2dp floats.
 */
class ReportsService
{
    private function nowParts(): array
    {
        $now = CarbonImmutable::now(config('app.business_timezone', 'Asia/Kolkata'));

        return [(int) $now->format('Y'), (int) $now->format('n')];
    }

    private function monthRange(int $y, int $m): array
    {
        $from = sprintf('%04d-%02d-01', $y, $m);
        $to = CarbonImmutable::create($y, $m, 1, 0, 0, 0, 'UTC')->endOfMonth()->format('Y-m-d');

        return [$from, $to];
    }

    public function attendance(string $companyId, ?int $year = null, ?int $month = null): array
    {
        [$cy, $cm] = $this->nowParts();
        $y = $year ?? $cy;
        $m = $month ?? $cm;
        [$from, $to] = $this->monthRange($y, $m);
        $records = DB::table('attendance_records as r')
            ->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->where('r.company_id', $companyId)
            ->whereBetween('r.date', [$from, $to])
            ->orderBy('r.date')->orderBy('r.employee_id')
            ->get(['r.date', 'r.status', 'r.late_minutes', 'e.employee_code', 'e.first_name', 'e.last_name', 'e.department']);

        return [
            'year' => $y,
            'month' => $m,
            'rows' => $records->map(fn ($r) => [
                'date' => Rows::day($r->date),
                'employeeCode' => $r->employee_code,
                'name' => Rows::name($r),
                'department' => $r->department ?? '',
                'status' => $r->status,
                'lateMinutes' => (int) ($r->late_minutes ?? 0),
            ])->all(),
        ];
    }

    public function leave(string $companyId, ?int $year = null): array
    {
        $y = $year ?? $this->nowParts()[0];
        $apps = DB::table('leave_applications as a')
            ->join('leave_types as t', 't.id', '=', 'a.leave_type_id')
            ->join('employees as e', 'e.id', '=', 'a.employee_id')
            ->where('a.company_id', $companyId)
            ->whereBetween('a.from_date', [sprintf('%04d-01-01', $y), sprintf('%04d-12-31', $y)])
            ->orderByDesc('a.from_date')->orderBy('a.id')
            ->get(['a.from_date', 'a.to_date', 'a.days', 'a.status', 't.code as leave_code', 'e.employee_code', 'e.first_name', 'e.last_name', 'e.department']);

        return [
            'year' => $y,
            'rows' => $apps->map(fn ($a) => [
                'employeeCode' => $a->employee_code,
                'name' => Rows::name($a),
                'department' => $a->department ?? '',
                'leaveType' => $a->leave_code,
                'from' => Rows::day($a->from_date),
                'to' => Rows::day($a->to_date),
                'days' => (float) $a->days,
                'status' => $a->status,
            ])->all(),
        ];
    }

    public function payroll(string $companyId, ?int $year = null, ?int $month = null): array
    {
        $q = DB::table('payroll_runs as p')
            ->join('payroll_lines as l', 'l.payroll_run_id', '=', 'p.id')
            ->join('employees as e', 'e.id', '=', 'l.employee_id')
            ->where('p.company_id', $companyId)
            ->whereIn('p.status', ['LOCKED', 'APPROVED', 'REVIEW']);
        if ($year) {
            $q->where('p.year', $year);
        }
        if ($month) {
            $q->where('p.month', $month);
        }
        $rows = $q->orderByDesc('p.year')->orderByDesc('p.month')->orderBy('l.created_at')->orderBy('l.id')
            ->get(['p.year', 'p.month', 'p.status', 'l.gross_earnings', 'l.total_deductions', 'l.net_pay', 'l.lop_days',
                'e.employee_code', 'e.first_name', 'e.last_name', 'e.department']);

        return ['rows' => $rows->map(fn ($l) => [
            'year' => (int) $l->year,
            'month' => (int) $l->month,
            'status' => $l->status,
            'employeeCode' => $l->employee_code,
            'name' => Rows::name($l),
            'department' => $l->department ?? '',
            'gross' => Money::toNumber($l->gross_earnings),
            'deductions' => Money::toNumber($l->total_deductions),
            'net' => Money::toNumber($l->net_pay),
            'lopDays' => (float) $l->lop_days,
        ])->all()];
    }

    public function employee(string $companyId): array
    {
        $employees = DB::table('employees as e')
            ->leftJoin('employees as m', 'm.id', '=', 'e.reporting_to_id')
            ->where('e.company_id', $companyId)
            ->orderBy('e.employee_code')
            ->get(['e.employee_code', 'e.first_name', 'e.last_name', 'e.email', 'e.mobile', 'e.department', 'e.designation',
                'e.status', 'e.is_active', 'e.joined_at', 'e.exit_at', 'm.employee_code as mgr_code', 'm.first_name as mgr_first']);

        return ['rows' => $employees->map(fn ($e) => [
            'employeeCode' => $e->employee_code,
            'name' => Rows::name($e),
            'email' => $e->email ?? '',
            'mobile' => $e->mobile ?? '',
            'department' => $e->department ?? '',
            'designation' => $e->designation ?? '',
            'status' => $e->status,
            'isActive' => (bool) $e->is_active,
            'joinedAt' => Rows::day($e->joined_at),
            'exitAt' => Rows::day($e->exit_at),
            'manager' => $e->mgr_code !== null ? $e->mgr_code.' '.$e->mgr_first : '',
        ])->all()];
    }

    public function department(string $companyId): array
    {
        $employees = DB::table('employees')->where('company_id', $companyId)->where('is_active', true)
            ->orderBy('created_at')->orderBy('id')->get(['department', 'status']);
        $map = [];
        foreach ($employees as $e) {
            $d = $e->department ?? 'Unassigned';
            $map[$d] ??= ['headcount' => 0, 'probation' => 0];
            $map[$d]['headcount']++;
            if ($e->status === 'PROBATION') {
                $map[$d]['probation']++;
            }
        }
        $rows = [];
        foreach ($map as $dept => $v) {
            $rows[] = ['department' => (string) $dept, 'headcount' => $v['headcount'], 'onProbation' => $v['probation']];
        }

        return ['rows' => $rows];
    }

    public function cost(string $companyId): array
    {
        $structures = DB::table('employee_salary_structures as s')
            ->join('employees as e', 'e.id', '=', 's.employee_id')
            ->where('s.company_id', $companyId)->where('s.is_active', true)->where('e.is_active', true)
            ->orderBy('e.employee_code')->orderBy('s.id')
            ->get(['s.id', 's.ctc_annual', 'e.employee_code', 'e.first_name', 'e.last_name', 'e.department']);
        $earn = [];
        if ($structures->isNotEmpty()) {
            $lines = DB::table('employee_salary_lines as l')
                ->join('salary_components as c', 'c.id', '=', 'l.component_id')
                ->whereIn('l.structure_id', $structures->pluck('id')->all())
                ->where('c.type', 'EARNING')->get(['l.structure_id', 'l.amount']);
            foreach ($lines->groupBy('structure_id') as $sid => $ls) {
                $earn[$sid] = $ls;
            }
        }
        $rows = [];
        $byDept = [];
        foreach ($structures as $s) {
            $monthly = Money::toNumber(Money::sumBy($earn[$s->id] ?? [], fn ($l) => $l->amount));
            $dept = $s->department ?? '';
            $rows[] = [
                'employeeCode' => $s->employee_code,
                'name' => Rows::name($s),
                'department' => $dept,
                'ctcAnnual' => Money::toNumber($s->ctc_annual),
                'monthlyEarnings' => $monthly,
            ];
            $byDept[$dept] = Money::toNumber(Money::add($byDept[$dept] ?? 0, $monthly));
        }

        return ['rows' => $rows, 'departmentMonthlyCost' => (object) $byDept];
    }

    public function compliance(string $companyId, ?int $year = null, ?int $month = null): array
    {
        [$cy, $cm] = $this->nowParts();
        $y = $year ?? $cy;
        $m = $month ?? $cm;
        $run = DB::table('payroll_runs')->where(['company_id' => $companyId, 'year' => $y, 'month' => $m])->first();
        if (! $run) {
            return ['year' => $y, 'month' => $m, 'rows' => [], 'note' => 'No payroll run for period'];
        }
        $lines = DB::table('payroll_lines as l')->join('employees as e', 'e.id', '=', 'l.employee_id')
            ->where('l.payroll_run_id', $run->id)->orderBy('l.created_at')->orderBy('l.id')
            ->get(['l.gross_earnings', 'l.net_pay', 'l.deductions_json', 'e.employee_code', 'e.first_name', 'e.last_name']);
        $rows = $lines->map(function ($l) {
            $ded = is_string($l->deductions_json) ? (json_decode($l->deductions_json, true) ?? []) : [];
            $find = function (string $code) use ($ded) {
                foreach ($ded as $d) {
                    if (is_array($d) && ($d['code'] ?? null) === $code) {
                        return $d['amount'] ?? 0;
                    }
                }

                return 0;
            };

            return [
                'employeeCode' => $l->employee_code,
                'name' => Rows::name($l),
                'gross' => Money::toNumber($l->gross_earnings),
                'pf' => $find('PF'),
                'professionalTax' => $find('PT'),
                'net' => Money::toNumber($l->net_pay),
            ];
        })->all();

        return ['year' => $y, 'month' => $m, 'status' => $run->status, 'rows' => $rows];
    }

    public function audit(string $companyId, int $limit = 200): array
    {
        $logs = DB::table('audit_logs')->where('company_id', $companyId)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(min(1000, max(1, $limit)))->get();

        return ['rows' => $logs->map(fn ($l) => [
            'at' => Rows::iso($l->created_at),
            'action' => $l->action,
            'entityType' => $l->entity_type,
            'entityId' => $l->entity_id ?? '',
            'actorId' => $l->actor_id ?? '',
        ])->all()];
    }

    public function performance(string $companyId, ?int $year = null): array
    {
        $cycle = $year ?? $this->nowParts()[0];
        $goals = DB::table('performance_goals as g')->join('employees as e', 'e.id', '=', 'g.employee_id')
            ->where('g.company_id', $companyId)->where('g.cycle_year', $cycle)
            ->orderByDesc('g.created_at')->orderBy('g.id')
            ->get(['g.employee_id', 'g.title', 'g.status', 'e.employee_code', 'e.first_name', 'e.last_name', 'e.department']);
        $reviews = DB::table('manager_reviews')->where(['company_id' => $companyId, 'cycle_year' => $cycle])->orderBy('created_at')->get();
        $promos = DB::table('promotion_recommendations')->where(['company_id' => $companyId, 'cycle_year' => $cycle])->orderBy('created_at')->get();
        $reviewMap = $reviews->keyBy('employee_id');
        $promoMap = $promos->keyBy('employee_id');

        return ['year' => $cycle, 'rows' => $goals->map(fn ($g) => [
            'employeeCode' => $g->employee_code,
            'name' => Rows::name($g),
            'department' => $g->department ?? '',
            'goal' => $g->title,
            'status' => $g->status,
            'rating' => isset($reviewMap[$g->employee_id]) ? (float) $reviewMap[$g->employee_id]->rating : '',
            'promotionRecommended' => isset($promoMap[$g->employee_id]) ? (bool) $promoMap[$g->employee_id]->recommended : false,
        ])->all()];
    }

    public function reimbursements(string $companyId): array
    {
        $claims = DB::table('reimbursement_claims as c')->join('employees as e', 'e.id', '=', 'c.employee_id')
            ->where('c.company_id', $companyId)->orderByDesc('c.created_at')->orderBy('c.id')
            ->get(['c.category', 'c.amount', 'c.status', 'c.created_at', 'e.employee_code', 'e.first_name', 'e.last_name', 'e.department']);

        return ['rows' => $claims->map(fn ($c) => [
            'employeeCode' => $c->employee_code,
            'name' => Rows::name($c),
            'department' => $c->department ?? '',
            'category' => $c->category,
            'amount' => Money::toNumber($c->amount),
            'status' => $c->status,
            'createdAt' => Rows::iso($c->created_at),
        ])->all()];
    }

    public function assets(string $companyId): array
    {
        $assets = DB::table('assets')->where('company_id', $companyId)->orderBy('asset_tag')->get();
        $latest = [];
        if ($assets->isNotEmpty()) {
            $allocs = DB::table('asset_allocations as a')->join('employees as e', 'e.id', '=', 'a.employee_id')
                ->whereIn('a.asset_id', $assets->pluck('id')->all())
                ->orderByDesc('a.allocated_at')->orderByDesc('a.id')
                ->get(['a.asset_id', 'e.employee_code', 'e.first_name', 'e.last_name']);
            foreach ($allocs as $a) {
                $latest[$a->asset_id] ??= $a;
            }
        }

        return ['rows' => $assets->map(function ($a) use ($latest) {
            $al = $latest[$a->id] ?? null;

            return [
                'assetTag' => $a->asset_tag,
                'name' => $a->name,
                'type' => $a->type,
                'status' => $a->status,
                'assignedTo' => $al ? trim($al->employee_code.' '.$al->first_name.' '.($al->last_name ?? '')) : '',
                'purchaseCost' => Money::toNumber($a->purchase_cost),
            ];
        })->all()];
    }

    public function exit(string $companyId): array
    {
        return ['rows' => $this->balanceFnf($companyId)['rows']];
    }

    public function esd(string $companyId): array
    {
        return ['rows' => $this->balanceDeposit($companyId)['rows']];
    }

    // ---- Balance sheets ----

    public function balanceLeave(string $companyId, ?int $year = null): array
    {
        $y = $year ?? $this->nowParts()[0];
        $balances = DB::table('leave_balances as b')
            ->join('leave_types as t', 't.id', '=', 'b.leave_type_id')
            ->join('employees as e', 'e.id', '=', 'b.employee_id')
            ->where('b.company_id', $companyId)->where('b.year', $y)
            ->orderBy('b.employee_id')->orderBy('b.id')
            ->get(['b.opening', 'b.accrued', 'b.carried_forward', 'b.adjusted', 'b.used', 'b.encashed', 't.code as leave_code',
                'e.employee_code', 'e.first_name', 'e.last_name', 'e.department']);

        return ['year' => $y, 'rows' => $balances->map(function ($b) {
            [$op, $ac, $cf, $adj, $used, $enc] = array_map('floatval', [$b->opening, $b->accrued, $b->carried_forward, $b->adjusted, $b->used, $b->encashed]);

            return [
                'employeeCode' => $b->employee_code,
                'name' => Rows::name($b),
                'department' => $b->department ?? '',
                'leaveType' => $b->leave_code,
                'opening' => $op,
                'accrued' => $ac,
                'used' => $used,
                'encashed' => $enc,
                'available' => $op + $ac + $cf + $adj - $used - $enc,
            ];
        })->all()];
    }

    public function balanceSalary(string $companyId): array
    {
        return $this->cost($companyId);
    }

    public function balanceDeposit(string $companyId): array
    {
        $employees = DB::table('employees')->where('company_id', $companyId)->where('is_active', true)
            ->orderBy('employee_code')->get(['id', 'employee_code', 'first_name', 'last_name', 'department']);
        $last = DB::table('esd_ledger')
            ->whereIn('employee_id', $employees->pluck('id')->all())
            ->orderBy('employee_id')->orderByDesc('created_at')->orderByDesc('id')
            ->get(['employee_id', 'balance_after'])->unique('employee_id')->keyBy('employee_id');

        return ['rows' => $employees->map(fn ($e) => [
            'employeeCode' => $e->employee_code,
            'name' => Rows::name($e),
            'department' => $e->department ?? '',
            'balance' => isset($last[$e->id]) ? Money::toNumber($last[$e->id]->balance_after) : 0,
        ])->all()];
    }

    public function balanceLoan(string $companyId, ?string $type = null): array
    {
        $q = DB::table('loan_advances as l')->join('employees as e', 'e.id', '=', 'l.employee_id')
            ->where('l.company_id', $companyId)->whereIn('l.status', ['ACTIVE', 'CLOSED', 'PENDING']);
        if ($type) {
            $q->where('l.type', $type);
        }
        $loans = $q->orderByDesc('l.created_at')->orderBy('l.id')
            ->get(['l.type', 'l.amount', 'l.outstanding', 'l.emi_amount', 'l.status', 'e.employee_code', 'e.first_name', 'e.last_name', 'e.department']);

        return ['rows' => $loans->map(fn ($l) => [
            'employeeCode' => $l->employee_code,
            'name' => Rows::name($l),
            'department' => $l->department ?? '',
            'type' => $l->type,
            'amount' => Money::toNumber($l->amount),
            'outstanding' => Money::toNumber($l->outstanding),
            'emiAmount' => Money::toNumber($l->emi_amount),
            'status' => $l->status,
        ])->all()];
    }

    public function balanceOvertime(string $companyId, ?int $year = null, ?int $month = null): array
    {
        $att = $this->attendance($companyId, $year, $month);
        $rows = array_values(array_filter($att['rows'], fn ($r) => in_array($r['status'], ['OD', 'HD'], true)));

        return ['year' => $att['year'], 'month' => $att['month'], 'rows' => $rows, 'note' => 'Proxy from OD/HD attendance statuses'];
    }

    public function balanceIncentive(string $companyId, ?int $year = null, ?int $month = null): array
    {
        $pay = $this->payroll($companyId, $year, $month);

        return ['rows' => array_map(fn ($r) => $r + ['note' => 'See payroll earnings INCENTIVE component in run detail'], $pay['rows'])];
    }

    public function balanceFnf(string $companyId): array
    {
        $fnfs = DB::table('fnf_settlements as f')
            ->join('employees as e', 'e.id', '=', 'f.employee_id')
            ->join('resignations as r', 'r.id', '=', 'f.resignation_id')
            ->where('f.company_id', $companyId)->orderByDesc('f.generated_at')->orderBy('f.id')
            ->get(['f.status', 'f.gross_credits', 'f.gross_debits', 'f.net_payable', 'r.last_working_day',
                'e.employee_code', 'e.first_name', 'e.last_name', 'e.department']);

        return ['rows' => $fnfs->map(fn ($f) => [
            'employeeCode' => $f->employee_code,
            'name' => Rows::name($f),
            'department' => $f->department ?? '',
            'status' => $f->status,
            'credits' => Money::toNumber($f->gross_credits),
            'debits' => Money::toNumber($f->gross_debits),
            'netPayable' => Money::toNumber($f->net_payable),
            'lastWorkingDay' => Rows::day($f->last_working_day),
        ])->all()];
    }

    /** @return array{title:string, rows:array<int,array<string,mixed>>} */
    public function resolveReport(string $companyId, string $kind, array $q = []): array
    {
        $year = $q['year'] ?? null;
        $month = $q['month'] ?? null;
        switch ($kind) {
            case 'attendance':
                $d = $this->attendance($companyId, $year, $month);

                return ['title' => "Attendance {$d['year']}-{$d['month']}", 'rows' => $d['rows']];
            case 'leave':
                $d = $this->leave($companyId, $year);

                return ['title' => "Leave {$d['year']}", 'rows' => $d['rows']];
            case 'payroll':
                return ['title' => 'Payroll', 'rows' => $this->payroll($companyId, $year, $month)['rows']];
            case 'employee':
                return ['title' => 'Employees', 'rows' => $this->employee($companyId)['rows']];
            case 'department':
                return ['title' => 'Departments', 'rows' => $this->department($companyId)['rows']];
            case 'cost':
                return ['title' => 'Cost', 'rows' => $this->cost($companyId)['rows']];
            case 'compliance':
                $d = $this->compliance($companyId, $year, $month);

                return ['title' => "Compliance {$d['year']}-{$d['month']}", 'rows' => $d['rows']];
            case 'audit':
                return ['title' => 'Audit log', 'rows' => $this->audit($companyId, $q['limit'] ?? 200)['rows']];
            case 'performance':
                $d = $this->performance($companyId, $year);

                return ['title' => "Performance {$d['year']}", 'rows' => $d['rows']];
            case 'reimbursement':
            case 'reimbursements':
                return ['title' => 'Reimbursements', 'rows' => $this->reimbursements($companyId)['rows']];
            case 'asset':
            case 'assets':
                return ['title' => 'Assets', 'rows' => $this->assets($companyId)['rows']];
            case 'exit':
                return ['title' => 'Exit & F&F', 'rows' => $this->exit($companyId)['rows']];
            case 'esd':
                return ['title' => 'ESD / Deposit', 'rows' => $this->esd($companyId)['rows']];
            default:
                throw new ApiException(404, "Unknown report: {$kind}");
        }
    }

    /** @return array{title:string, rows:array<int,array<string,mixed>>} */
    public function resolveBalance(string $companyId, string $kind, array $q = []): array
    {
        $year = $q['year'] ?? null;
        $month = $q['month'] ?? null;
        switch ($kind) {
            case 'leave':
                $d = $this->balanceLeave($companyId, $year);

                return ['title' => "Leave balance {$d['year']}", 'rows' => $d['rows']];
            case 'salary':
                return ['title' => 'Salary balance', 'rows' => $this->balanceSalary($companyId)['rows']];
            case 'deposit':
                return ['title' => 'ESD deposit balance', 'rows' => $this->balanceDeposit($companyId)['rows']];
            case 'loan':
                return ['title' => 'Loan balance', 'rows' => $this->balanceLoan($companyId, 'LOAN')['rows']];
            case 'advance':
                return ['title' => 'Advance balance', 'rows' => $this->balanceLoan($companyId, 'ADVANCE')['rows']];
            case 'overtime':
                return ['title' => 'Overtime (proxy)', 'rows' => $this->balanceOvertime($companyId, $year, $month)['rows']];
            case 'incentive':
                return ['title' => 'Incentive', 'rows' => $this->balanceIncentive($companyId, $year, $month)['rows']];
            case 'fnf':
                return ['title' => 'F&F settlements', 'rows' => $this->balanceFnf($companyId)['rows']];
            default:
                throw new ApiException(404, "Unknown balance sheet: {$kind}");
        }
    }
}
