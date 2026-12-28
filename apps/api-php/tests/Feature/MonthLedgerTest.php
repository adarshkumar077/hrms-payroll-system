<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeePayrollConfig;
use App\Models\Holiday;
use App\Models\LeaveApplication;
use App\Models\LeaveType;
use App\Services\Ledger\MonthLedger;
use App\Services\Payroll\PayrollService;
use App\Support\AuthUser;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Fixtures;
use Tests\TestCase;

/**
 * Every rule in docs/ATTENDANCE-PAYROLL-RULES.md, on March 2027:
 * 31 days; Sundays 7/14/21/28 + last Saturday 27 = 5 weekly offs; 26 working days.
 */
class MonthLedgerTest extends TestCase
{
    use DatabaseTransactions;

    private const WEEKLY_OFFS = ['2027-03-07', '2027-03-14', '2027-03-21', '2027-03-27', '2027-03-28'];

    private Company $co;

    protected function setUp(): void
    {
        parent::setUp();
        MonthLedger::$todayOverride = '2027-12-31';
        $this->co = Fixtures::company();
        Settings::put($this->co->id, 'incentive.amount', 500);
    }

    protected function tearDown(): void
    {
        MonthLedger::$todayOverride = null;
        parent::tearDown();
    }

    private function emp(int|float|null $gross = 31000, array $deductions = [], array $attrs = []): Employee
    {
        $e = Fixtures::employee($this->co, $attrs);
        if ($gross !== null) {
            EmployeePayrollConfig::create([
                'company_id' => $this->co->id, 'employee_id' => $e->id, 'gross_monthly' => $gross, 'effective_from' => '2027-01-01',
                'config_json' => ['allowances' => ['custom' => []], 'deductions' => $deductions + [
                    'pf' => ['enabled' => false], 'tds' => ['enabled' => true, 'mode' => 'statutory'], 'esi' => ['enabled' => false],
                    'professionalTax' => ['enabled' => false, 'amount' => 0], 'esd' => ['enabled' => false], 'custom' => [],
                ]],
            ]);
        }

        return $e;
    }

    private function rec(Employee $e, string $date, string $status, array $extra = []): void
    {
        AttendanceRecord::create(['company_id' => $this->co->id, 'employee_id' => $e->id, 'date' => $date, 'status' => $status] + $extra);
    }

    /** Present on every working day (weekly offs left to the calendar). */
    private function presentAll(Employee $e, array $except = []): void
    {
        for ($d = 1; $d <= 31; $d++) {
            $k = sprintf('2027-03-%02d', $d);
            if (! in_array($k, self::WEEKLY_OFFS, true) && ! in_array($k, $except, true)) {
                $this->rec($e, $k, 'P');
            }
        }
    }

    private function late(Employee $e, string $date, array $extra = []): void
    {
        $this->rec($e, $date, $extra['status'] ?? 'L', [
            'is_late' => true, 'late_minutes' => 20, 'check_in_at' => "{$date} 04:55:00", 'check_out_at' => "{$date} 13:30:00", 'work_minutes' => 515,
        ] + $extra);
    }

    private function ledger(Employee $e): array
    {
        return app(MonthLedger::class)->forEmployee($this->co->id, $e->id, 2027, 3);
    }

    public function test_no_entries_past_working_days_are_absent_weekly_offs_paid(): void
    {
        $l = $this->ledger($this->emp());
        $this->assertSame(26, $l['counts']['absent']);
        $this->assertSame(5, $l['counts']['paidWeeklyOffs']);
        $this->assertEquals(5, $l['paidDays']);
        $this->assertEquals(5000, $l['earnings']['base']);           // 31000 × 5 ÷ 31
        $this->assertEquals(1000, $l['dailySalary']);
        $this->assertFalse($l['incentive']['eligible']);
    }

    public function test_full_month_pays_exact_gross_incentive_pf_fixed_and_tds_one_percent(): void
    {
        $e = $this->emp(25000, ['pf' => ['enabled' => true, 'mode' => 'statutory']]);
        $this->presentAll($e);
        $l = $this->ledger($e);
        $this->assertEquals(31, $l['paidDays']);
        $this->assertEquals(25000, $l['earnings']['base']);
        $this->assertTrue($l['incentive']['eligible']);
        $this->assertEquals(500, $l['earnings']['incentive']);
        $this->assertEquals(3600, $l['deductions']['pf']);          // fixed, not 12% statutory
        $this->assertEquals(255, $l['deductions']['tds']);          // 1% of 25,500
        $this->assertEquals(25500 - 3600 - 255, $l['netPayable']);
    }

    public function test_tds_on_gross_setting(): void
    {
        Settings::put($this->co->id, 'payroll.tds_base', 'gross');
        $e = $this->emp(25000);
        $this->presentAll($e, ['2027-03-01']);
        $l = $this->ledger($e);
        $this->assertEquals(250, $l['deductions']['tds']);
        $this->assertSame('1% of monthly gross', $l['deductions']['tdsBasis']);
    }

    public function test_every_third_late_mark_is_a_half_day_and_kills_incentive(): void
    {
        $e = $this->emp();
        $lates = ['2027-03-01', '2027-03-02', '2027-03-03', '2027-03-04', '2027-03-05', '2027-03-06', '2027-03-08'];
        foreach ($lates as $d) {
            $this->late($e, $d);
        }
        $this->presentAll($e, $lates);
        $l = $this->ledger($e);
        $byDate = collect($l['days'])->keyBy('date');
        $this->assertSame(7, $l['counts']['late']);
        $this->assertSame(2, $l['counts']['lateHalfDays']);
        $this->assertSame('HD', $byDate['2027-03-03']['status']);
        $this->assertTrue($byDate['2027-03-03']['lateConverted']);
        $this->assertSame('HD', $byDate['2027-03-06']['status']);
        $this->assertSame('L', $byDate['2027-03-08']['status']);
        $this->assertEquals(30, $l['paidDays']);
        $this->assertEquals(500, $byDate['2027-03-03']['earning']);
        $this->assertFalse($l['incentive']['eligible']);
    }

    public function test_two_late_marks_keep_incentive(): void
    {
        $e = $this->emp();
        $this->late($e, '2027-03-01');
        $this->late($e, '2027-03-02');
        $this->presentAll($e, ['2027-03-01', '2027-03-02']);
        $l = $this->ledger($e);
        $this->assertSame(2, $l['counts']['late']);
        $this->assertTrue($l['incentive']['eligible']);
    }

    public function test_super_admin_status_is_never_overwritten_by_the_late_cycle(): void
    {
        $e = $this->emp();
        $this->late($e, '2027-03-01');
        $this->late($e, '2027-03-02');
        $this->late($e, '2027-03-03', ['status' => 'P', 'status_override' => true]);
        $this->presentAll($e, ['2027-03-01', '2027-03-02', '2027-03-03']);
        $d = collect($this->ledger($e)['days'])->keyBy('date')['2027-03-03'];
        $this->assertSame('P', $d['status']);
        $this->assertFalse($d['lateConverted']);
    }

    public function test_paid_and_unpaid_holidays_and_unpaid_weekly_off(): void
    {
        Holiday::create(['company_id' => $this->co->id, 'name' => 'Festival', 'date' => '2027-03-10', 'is_paid' => true]);
        Holiday::create(['company_id' => $this->co->id, 'name' => 'Unpaid Holiday', 'date' => '2027-03-11', 'is_paid' => false]);
        Holiday::create(['company_id' => $this->co->id, 'name' => 'Unpaid Sunday', 'date' => '2027-03-07', 'is_paid' => false, 'day_status' => 'WO']);
        $e = $this->emp();
        $this->presentAll($e, ['2027-03-10', '2027-03-11']);
        $l = $this->ledger($e);
        $this->assertSame(1, $l['counts']['paidHolidays']);
        $this->assertSame(1, $l['counts']['unpaidHolidays']);
        $this->assertSame(1, $l['counts']['unpaidWeeklyOffs']);
        $this->assertSame(4, $l['counts']['paidWeeklyOffs']);
        $this->assertEquals(29, $l['paidDays']);
        $this->assertEquals(29000, $l['earnings']['base']);
    }

    public function test_approved_leave_becomes_pl_or_ulob(): void
    {
        $pl = LeaveType::create(['company_id' => $this->co->id, 'code' => 'PL', 'name' => 'Paid Leave', 'is_paid' => true]);
        $lwp = LeaveType::create(['company_id' => $this->co->id, 'code' => 'LWP', 'name' => 'Leave Without Pay', 'is_paid' => false]);
        $e = $this->emp();
        foreach ([[$pl, '2027-03-02'], [$lwp, '2027-03-03']] as [$t, $d]) {
            LeaveApplication::create(['company_id' => $this->co->id, 'employee_id' => $e->id, 'leave_type_id' => $t->id,
                'from_date' => $d, 'to_date' => $d, 'days' => 1, 'status' => 'APPROVED']);
        }
        $this->presentAll($e, ['2027-03-02', '2027-03-03']);
        $l = $this->ledger($e);
        $byDate = collect($l['days'])->keyBy('date');
        $this->assertSame('PL', $byDate['2027-03-02']['status']);
        $this->assertSame('ULOB', $byDate['2027-03-03']['status']);
        $this->assertEquals(30, $l['paidDays']);
    }

    public function test_fourth_ulob_in_six_months_costs_two_days_with_warning_from_third(): void
    {
        $e = $this->emp();
        $this->rec($e, '2026-08-05', 'ULOB');   // older than 6 months → ignored
        $this->rec($e, '2026-10-05', 'ULOB');
        $this->rec($e, '2027-01-12', 'ULOB');
        $this->rec($e, '2027-02-09', 'ULOB');
        $this->rec($e, '2027-03-02', 'ULOB');   // 4th in window
        $this->presentAll($e, ['2027-03-02']);
        $l = $this->ledger($e);
        $d = collect($l['days'])->keyBy('date')['2027-03-02'];
        $this->assertSame(4, $d['ulobNo']);
        $this->assertEquals(1, $d['ulobPenaltyDays']);
        $this->assertEquals(-1000, $d['earning']);
        $this->assertTrue($l['ulob']['warning']);
        $this->assertEquals(29, $l['paidDays']);        // 31 − ULOB day − 1 penalty day
    }

    public function test_third_ulob_only_warns(): void
    {
        $e = $this->emp();
        $this->rec($e, '2027-01-12', 'ULOB');
        $this->rec($e, '2027-02-09', 'ULOB');
        $this->rec($e, '2027-03-02', 'ULOB');
        $this->presentAll($e, ['2027-03-02']);
        $l = $this->ledger($e);
        $this->assertTrue($l['ulob']['warning']);
        $this->assertSame(0, $l['counts']['ulobPenaltyDays']);
        $this->assertEquals(30, $l['paidDays']);
    }

    public function test_joining_mid_month_and_future_days_are_not_counted(): void
    {
        $e = $this->emp(31000, [], ['joined_at' => '2027-03-16 00:00:00']);
        $this->presentAll($e);
        $l = $this->ledger($e);
        $this->assertSame(15, $l['counts']['notCountedDays']);
        $this->assertEquals(16, $l['paidDays']);
        $this->assertEquals(16000, $l['earnings']['base']);

        MonthLedger::$todayOverride = '2027-03-10';
        $f = $this->emp();
        $this->presentAll($f);
        $lf = $this->ledger($f);
        $this->assertSame(21, $lf['counts']['notCountedDays']);   // 11th–31st
        $this->assertEquals(10, $lf['paidDays']);
    }

    public function test_no_salary_configured_gives_nulls_not_zeros(): void
    {
        $l = $this->ledger($this->emp(null));
        $this->assertNull($l['grossMonthly']);
        $this->assertNull($l['dailySalary']);
        $this->assertNull($l['netPayable']);
        $this->assertNull($l['days'][0]['earning']);
    }

    public function test_missing_checkout_counts_no_overtime(): void
    {
        $e = $this->emp();
        $this->rec($e, '2027-03-01', 'P', ['check_in_at' => '2027-03-01 04:30:00', 'check_out_at' => '2027-03-01 15:30:00',
            'work_minutes' => 480, 'overtime_minutes' => 165, 'check_out_source' => 'SYSTEM_LOGOUT']);
        $this->presentAll($e, ['2027-03-01']);
        $l = $this->ledger($e);
        $this->assertSame(1, $l['counts']['missingCheckouts']);
        $this->assertSame(0, $l['counts']['overtimeMinutes']);
    }

    public function test_payroll_run_equals_ledger_and_endpoint_scopes(): void
    {
        $e = $this->emp(25000, ['pf' => ['enabled' => true, 'mode' => 'fixed', 'value' => 3600]]);
        $this->late($e, '2027-03-01');
        $this->presentAll($e, ['2027-03-01', '2027-03-02']);
        $l = $this->ledger($e);
        $sa = new AuthUser('sa', $this->co->id, null, null, 'SA', ['SUPER_ADMIN'], null, [], false, 'ACTIVE');
        $run = app(PayrollService::class)->generate($sa, 2027, 3);
        $line = $run->lines->firstWhere('employee_id', $e->id);
        $this->assertEquals($l['netPayable'], $line->net_pay->toFloat());
        $this->assertEquals(1, $line->lop_days);

        $other = $this->emp();
        $me = Fixtures::user($this->co, 'EMPLOYEE', $e);
        $res = $this->getJson("/api/v1/attendance/ledger?year=2027&month=3&employeeId={$other->id}", $this->authHeaders($me, ['EMPLOYEE']))->assertOk();
        $this->assertSame($e->id, $res->json('employee.id'));
        $hr = Fixtures::user($this->co, 'HR');
        $all = $this->getJson('/api/v1/attendance/ledger?year=2027&month=3', $this->authHeaders($hr, ['HR']))->assertOk();
        $this->assertCount(2, $all->json('employees'));
        $this->getJson('/api/v1/attendance/ledger?year=2027&month=13', $this->authHeaders($hr, ['HR']))->assertStatus(400);
    }

    public function test_approve_refuses_a_run_that_attendance_has_changed_since(): void
    {
        $e = $this->emp(25000);
        $this->presentAll($e);
        $sa = new AuthUser('sa', $this->co->id, null, null, 'SA', ['SUPER_ADMIN'], null, [], false, 'ACTIVE');
        $svc = app(PayrollService::class);
        $run = $svc->generate($sa, 2027, 3);
        AttendanceRecord::where('employee_id', $e->id)->where('date', '2027-03-02')->update(['status' => 'A', 'status_override' => true]);
        try {
            $svc->approve($sa, $run->id);
            $this->fail('stale run approved');
        } catch (\App\Exceptions\ApiException $ex) {
            $this->assertStringContainsString('Regenerate payroll before approving', $ex->getMessage());
        }
        $run = $svc->generate($sa, 2027, 3);
        $this->assertSame('LOCKED', $svc->approve($sa, $run->id)->status);
    }

    public function test_ledger_still_equals_payslip_after_approval_settles_reimbursements(): void
    {
        $e = $this->emp(25000, ['esd' => ['enabled' => true, 'amount' => 500, 'type' => 'monthly', 'totalAmount' => 500, 'deductedToDate' => 0]]);
        $this->presentAll($e);
        \App\Models\ReimbursementClaim::create(['company_id' => $this->co->id, 'employee_id' => $e->id, 'category' => 'Travel', 'amount' => 1200, 'status' => 'APPROVED']);
        $sa = new AuthUser('sa', $this->co->id, null, null, 'SA', ['SUPER_ADMIN'], null, [], false, 'ACTIVE');
        $svc = app(PayrollService::class);
        $run = $svc->approve($sa, $svc->generate($sa, 2027, 3)->id);
        $line = $run->lines->firstWhere('employee_id', $e->id);
        $l = $this->ledger($e);
        $this->assertEquals(1200, collect($l['earnings']['extra'])->firstWhere('code', 'REIMB')['amount']);
        $this->assertEquals(500, $l['deductions']['esd']);
        $this->assertEquals($line->net_pay->toFloat(), $l['netPayable']);
    }
}
