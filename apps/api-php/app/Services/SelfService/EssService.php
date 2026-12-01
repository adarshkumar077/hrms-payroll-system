<?php

namespace App\Services\SelfService;

use App\Exceptions\ApiException;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeSalaryStructure;
use App\Models\PayrollLine;
use App\Services\Reports\Rows;
use App\Support\AuthUser;
use App\Support\Money;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Port of the /me routes of apps/api/src/aggregation/ess.service.ts. Every read is scoped to
 * the caller's own employee id. Direct queries (no other module's services).
 */
class EssService
{
    private const READABLE_RUNS = ['APPROVED', 'LOCKED'];

    private function requireEmployee(AuthUser $u): string
    {
        if (! $u->employeeId) {
            throw new ApiException(403, 'No employee profile');
        }

        return $u->employeeId;
    }

    private function nowParts(): array
    {
        $now = CarbonImmutable::now(config('app.business_timezone', 'Asia/Kolkata'));

        return [(int) $now->format('Y'), (int) $now->format('n')];
    }

    /** Employee detail incl. relations (Node: employees.getMe -> getScoped + employeeInclude). */
    public function profile(AuthUser $u): array
    {
        if (! $u->employeeId) {
            throw new ApiException(403, 'No employee profile linked to this account');
        }

        return $this->employeeDetail($u->companyId, $u->employeeId);
    }

    public function employeeDetail(string $companyId, string $employeeId): array
    {
        $emp = Employee::query()->where(['id' => $employeeId, 'company_id' => $companyId])->first();
        if (! $emp) {
            throw new ApiException(404, 'Employee not found');
        }
        $out = $emp->toApi();
        $one = fn (string $table) => ($r = DB::table($table)->where('employee_id', $employeeId)->first()) ? Rows::camel($r) : null;
        $many = fn (string $table, ?string $order = null) => DB::table($table)->where('employee_id', $employeeId)
            ->orderBy($order ?? 'created_at')->orderBy('id')->get()
            ->map(fn ($r) => Rows::camel($r, [], [], [], ['date_of_birth', 'offer_date', 'contract_end_at']))->all();
        $out['personal'] = $one('employee_personal');
        $out['employment'] = $one('employee_employment');
        $out['bank'] = $one('employee_bank');
        $out['government'] = $one('employee_government');
        $out['familyMembers'] = $many('employee_family_members');
        $out['emergencyContacts'] = $many('employee_emergency_contacts');
        $out['statusHistory'] = DB::table('employee_status_history')->where('employee_id', $employeeId)
            ->orderByDesc('effective_at')->orderByDesc('id')->limit(20)->get()
            ->map(fn ($r) => Rows::camel($r))->all();
        $user = DB::table('users')->where('employee_id', $employeeId)
            ->first(['id', 'login_id', 'email', 'mobile', 'status', 'locked_at', 'failed_login_attempts']);
        $out['user'] = $user ? Rows::camel($user) : null;
        $mgr = $emp->reporting_to_id
            ? DB::table('employees')->where('id', $emp->reporting_to_id)->first(['id', 'employee_code', 'first_name', 'last_name'])
            : null;
        $out['reportingTo'] = $mgr ? Rows::camel($mgr) : null;

        return $out;
    }

    public function home(AuthUser $u): array
    {
        $employeeId = $this->requireEmployee($u);
        $profile = $this->profile($u);
        $visible = ['PENDING', 'SENT'];
        $notifications = DB::table('notifications')
            ->where('company_id', $u->companyId)
            ->where(fn ($q) => $q->where('employee_id', $employeeId)->orWhereNull('employee_id'))
            ->whereIn('status', $visible)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(10)->get()
            ->map(fn ($r) => Rows::camel($r))->all();
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v');
        $announcements = DB::table('announcements')
            ->where('company_id', $u->companyId)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->orderByDesc('published_at')->orderByDesc('id')->limit(5)->get()
            ->map(fn ($r) => Rows::camel($r))->all();
        $unread = DB::table('notifications')->where('employee_id', $employeeId)->whereIn('status', $visible)->whereNull('read_at')->count();

        return ['profile' => $profile, 'unreadNotifications' => $unread, 'notifications' => $notifications, 'announcements' => $announcements];
    }

    public function myAttendance(AuthUser $u, ?int $year, ?int $month): array
    {
        $employeeId = $this->requireEmployee($u);
        [$cy, $cm] = $this->nowParts();
        $y = $year ?? $cy;
        $m = $month ?? $cm;
        $from = sprintf('%04d-%02d-01', $y, $m);
        $to = CarbonImmutable::create($y, $m, 1, 0, 0, 0, 'UTC')->endOfMonth()->format('Y-m-d');
        $records = AttendanceRecord::query()->where('employee_id', $employeeId)
            ->whereBetween('date', [$from, $to])->orderBy('date')->get();
        $api = $records->map(fn ($r) => AttendancePrivacy::sanitize($r->toApi(), false))->all();

        // counters = attendance.mySummary (same month): records, counts, counter, incentive
        $counts = [];
        foreach ($records as $r) {
            $counts[$r->status] = ($counts[$r->status] ?? 0) + 1;
        }
        $counter = DB::table('employee_attendance_counters')->where('employee_id', $employeeId)->first();
        $late = $counter ? (int) $counter->late_mark_count : 0;
        $enabled = Settings::bool($u->companyId, 'incentive.enabled', true);
        $amount = Settings::number($u->companyId, 'incentive.amount', 0);
        $maxLate = Settings::number($u->companyId, 'incentive.max_late_marks', 0);

        return [
            'year' => $y,
            'month' => $m,
            'records' => $api,
            'counters' => [
                'year' => $y,
                'month' => $m,
                'records' => $api,
                'counts' => (object) $counts,
                'counter' => $counter ? Rows::camel($counter, [], [], [], ['window_start', 'window_end']) : null,
                'incentive' => [
                    'enabled' => $enabled,
                    'amount' => $amount,
                    'maxLateMarks' => $maxLate,
                    'currentLateMarks' => $late,
                    'eligible' => $enabled && $late <= $maxLate,
                ],
            ],
        ];
    }

    public function myPayslips(AuthUser $u): array
    {
        $employeeId = $this->requireEmployee($u);
        $lines = PayrollLine::query()->where('employee_id', $employeeId)
            ->whereHas('payrollRun', fn ($q) => $q->whereIn('status', self::READABLE_RUNS))
            ->with('payrollRun')->orderByDesc('created_at')->orderByDesc('id')->get();

        return $lines->map(fn ($l) => $l->toApi())->all();
    }

    public function myReports(AuthUser $u): array
    {
        $employeeId = $this->requireEmployee($u);
        $att = DB::table('attendance_records')->where('employee_id', $employeeId)->count();
        $leaves = DB::table('leave_applications')->where('employee_id', $employeeId)->count();
        $slips = DB::table('payroll_lines as l')->join('payroll_runs as r', 'r.id', '=', 'l.payroll_run_id')
            ->where('l.employee_id', $employeeId)->whereIn('r.status', self::READABLE_RUNS)->count();
        $loans = DB::table('loan_advances')->where('employee_id', $employeeId)->count();
        $tickets = DB::table('tickets')->where('requester_id', $employeeId)->count();

        return ['links' => [
            ['key' => 'attendance', 'path' => '/me/attendance', 'count' => $att],
            ['key' => 'leaves', 'path' => '/me/leave/applications', 'count' => $leaves],
            ['key' => 'payslips', 'path' => '/me/payslips', 'count' => $slips],
            ['key' => 'loans', 'path' => '/me/loans', 'count' => $loans],
            ['key' => 'tickets', 'path' => '/tickets?mine=1', 'count' => $tickets],
        ]];
    }

    public function patchProfile(): never
    {
        throw new ApiException(403, 'Employees cannot edit their profile. Contact HR or Super Admin to request changes.');
    }

    public function mySalary(AuthUser $u): array
    {
        $employeeId = $this->requireEmployee($u);
        $s = EmployeeSalaryStructure::query()->where(['employee_id' => $employeeId, 'is_active' => true])
            ->with('lines.component')->orderByDesc('effective_from')->orderByDesc('id')->first();
        if (! $s) {
            throw new ApiException(404, 'No active salary structure');
        }

        return $s->toApi();
    }

    public function myDeposits(AuthUser $u): array
    {
        $employeeId = $this->requireEmployee($u);
        $ledger = DB::table('esd_ledger')->where('employee_id', $employeeId)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get();

        return [
            'balance' => $ledger->isNotEmpty() ? Money::toNumber($ledger->first()->balance_after) : 0,
            'ledger' => $ledger->map(fn ($r) => Rows::camel($r, ['amount', 'balance_after']))->all(),
        ];
    }

    private function loansOfType(AuthUser $u, string $type): array
    {
        $employeeId = $this->requireEmployee($u);
        $loans = DB::table('loan_advances')->where(['employee_id' => $employeeId, 'type' => $type])
            ->orderByDesc('created_at')->orderByDesc('id')->get();
        $emis = $loans->isEmpty() ? collect() : DB::table('loan_emi_schedules')
            ->whereIn('loan_advance_id', $loans->pluck('id')->all())->orderBy('installment_no')->get()->groupBy('loan_advance_id');

        return $loans->map(function ($l) use ($emis) {
            $row = Rows::camel($l, ['amount', 'emi_amount', 'outstanding'], ['interest_rate']);
            $row['emis'] = ($emis[$l->id] ?? collect())->map(fn ($e) => Rows::camel($e, ['amount']))->values()->all();

            return $row;
        })->all();
    }

    public function myLoans(AuthUser $u): array
    {
        return $this->loansOfType($u, 'LOAN');
    }

    public function myAdvances(AuthUser $u): array
    {
        return $this->loansOfType($u, 'ADVANCE');
    }
}
