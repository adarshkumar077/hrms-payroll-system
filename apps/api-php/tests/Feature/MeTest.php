<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeSalaryLine;
use App\Models\EmployeeSalaryStructure;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\SalaryComponent;
use App\Models\User;
use App\Support\Cuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\Fixtures;
use Tests\TestCase;

class MeTest extends TestCase
{
    use DatabaseTransactions;

    private Company $co;

    private Employee $emp;

    private Employee $other;

    private User $me;

    private User $otherUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->co = Fixtures::company();
        $this->emp = Fixtures::employee($this->co, ['employee_code' => 'M001', 'first_name' => 'Mina', 'department' => 'Ops']);
        $this->other = Fixtures::employee($this->co, ['employee_code' => 'M002', 'first_name' => 'Other']);
        $this->me = Fixtures::user($this->co, 'EMPLOYEE', $this->emp);
        $this->otherUser = Fixtures::user($this->co, 'EMPLOYEE', $this->other);
    }

    private function h(?User $u = null): array
    {
        return $this->authHeaders($u ?? $this->me);
    }

    private function payslip(Employee $e, string $status, int $month): PayrollRun
    {
        $run = PayrollRun::firstOrCreate(['company_id' => $this->co->id, 'year' => 2026, 'month' => $month], ['status' => $status]);
        PayrollLine::create(['payroll_run_id' => $run->id, 'company_id' => $this->co->id, 'employee_id' => $e->id,
            'earnings_json' => [['code' => 'BASIC', 'amount' => 100]], 'deductions_json' => [],
            'gross_earnings' => '1000.5', 'total_deductions' => 0, 'net_pay' => '1000.5']);

        return $run;
    }

    public function test_all_me_routes_require_auth(): void
    {
        foreach (['me', 'me/attendance', 'me/payslips', 'me/reports', 'me/salary', 'me/deposits', 'me/loans', 'me/advances'] as $p) {
            $this->getJson("/api/v1/{$p}")->assertStatus(401);
        }
    }

    public function test_user_without_employee_profile_gets_403(): void
    {
        $noProfile = Fixtures::user($this->co, 'HR');
        foreach (['me', 'me/attendance', 'me/payslips', 'me/reports', 'me/salary', 'me/deposits', 'me/loans', 'me/advances'] as $p) {
            $this->getJson("/api/v1/{$p}", $this->h($noProfile))->assertStatus(403)->assertJsonPath('message', 'No employee profile');
        }
    }

    public function test_home_payload(): void
    {
        DB::table('employee_personal')->insert(['id' => Cuid::generate(), 'employee_id' => $this->emp->id, 'city' => 'Pune', 'updated_at' => now()]);
        $n = fn (?string $emp, string $status, ?string $read, string $at) => DB::table('notifications')->insert([
            'id' => Cuid::generate(), 'company_id' => $this->co->id, 'employee_id' => $emp, 'title' => "t-$status-$at", 'body' => 'b',
            'status' => $status, 'read_at' => $read, 'created_at' => $at,
        ]);
        $n($this->emp->id, 'SENT', null, '2026-05-01 00:00:00');
        $n($this->emp->id, 'SENT', '2026-05-02 00:00:00', '2026-05-02 00:00:00');
        $n(null, 'PENDING', null, '2026-05-03 00:00:00');
        $n($this->other->id, 'SENT', null, '2026-05-04 00:00:00');
        $n($this->emp->id, 'FAILED', null, '2026-05-05 00:00:00');
        $a = fn (string $title, ?string $exp, string $pub) => DB::table('announcements')->insert([
            'id' => Cuid::generate(), 'company_id' => $this->co->id, 'title' => $title, 'body' => 'x', 'published_at' => $pub,
            'expires_at' => $exp, 'updated_at' => $pub,
        ]);
        $a('live', null, '2026-05-01 00:00:00');
        $a('expired', '2020-01-01 00:00:00', '2026-05-02 00:00:00');
        $a('future', '2999-01-01 00:00:00', '2026-05-03 00:00:00');

        $res = $this->getJson('/api/v1/me', $this->h())->assertOk();
        $this->assertSame(['profile', 'unreadNotifications', 'notifications', 'announcements'], array_keys($res->json()));
        $this->assertSame('M001', $res->json('profile.employeeCode'));
        $this->assertSame('Pune', $res->json('profile.personal.city'));
        $this->assertNull($res->json('profile.bank'));
        $this->assertSame([], $res->json('profile.familyMembers'));
        $this->assertSame($this->me->id, $res->json('profile.user.id'));
        $this->assertSame(1, $res->json('unreadNotifications'));
        $this->assertSame(['t-PENDING-2026-05-03 00:00:00', 't-SENT-2026-05-02 00:00:00', 't-SENT-2026-05-01 00:00:00'], array_column($res->json('notifications'), 'title'));
        $this->assertSame(['future', 'live'], array_column($res->json('announcements'), 'title'));
    }

    public function test_attendance_is_own_records_only_and_sanitized(): void
    {
        AttendanceRecord::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'date' => '2026-06-10', 'status' => 'P',
            'latitude' => 12.5, 'selfie_url' => 'http://x/s.jpg', 'check_out_source' => 'SYSTEM_LOGOUT', 'source_note' => 'secret']);
        AttendanceRecord::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'date' => '2026-06-11', 'status' => 'P']);
        AttendanceRecord::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'date' => '2026-06-12', 'status' => 'A']);
        AttendanceRecord::create(['company_id' => $this->co->id, 'employee_id' => $this->other->id, 'date' => '2026-06-10', 'status' => 'P']);
        DB::table('employee_attendance_counters')->insert(['id' => Cuid::generate(), 'company_id' => $this->co->id, 'employee_id' => $this->emp->id,
            'late_mark_count' => 2, 'window_start' => '2026-01-01', 'window_end' => '2026-07-01', 'updated_at' => '2026-01-01 00:00:00']);
        DB::table('company_settings')->insert(['id' => Cuid::generate(), 'company_id' => $this->co->id, 'key' => 'incentive.max_late_marks',
            'value' => json_encode(3), 'updated_at' => '2026-01-01 00:00:00']);

        $res = $this->getJson('/api/v1/me/attendance?year=2026&month=6', $this->h())->assertOk();
        $this->assertSame(['year' => 2026, 'month' => 6], array_intersect_key($res->json(), ['year' => 0, 'month' => 0]));
        $this->assertCount(3, $res->json('records'));
        $first = $res->json('records.0');
        $this->assertSame('2026-06-10T00:00:00.000Z', $first['date']);
        $this->assertSame('Auto Checkout', $first['checkOutLabel']);
        foreach (['latitude', 'selfieUrl', 'sourceNote'] as $k) {
            $this->assertArrayNotHasKey($k, $first);
        }
        $c = $res->json('counters');
        $this->assertSame(['P' => 2, 'A' => 1], $c['counts']);
        $this->assertSame(2, $c['counter']['lateMarkCount']);
        $this->assertSame('2026-07-01T00:00:00.000Z', $c['counter']['windowEnd']);
        // Incentive is read from the MonthLedger (rules §6): June 2026 has absent days and no salary.
        $this->assertSame(['year' => 2026, 'month' => 6, 'enabled' => true, 'amount' => 0, 'maxLateMarks' => 3, 'currentLateMarks' => 0,
            'eligible' => false, 'reasons' => ['No salary configured']], $c['incentive']);
        $this->assertSame(['inWindow' => 0, 'warning' => false, 'windowMonths' => 6], $c['ulob']);
        $this->assertCount(3, $c['records']);

        // other employee sees only their own
        $this->getJson('/api/v1/me/attendance?year=2026&month=6', $this->h($this->otherUser))->assertJsonCount(1, 'records');
        $this->getJson('/api/v1/me/attendance?year=2026&month=7', $this->h())->assertJsonCount(0, 'records');
    }

    public function test_payslips_only_visible_for_approved_or_locked_runs_and_own(): void
    {
        $this->payslip($this->emp, 'LOCKED', 4);
        $this->payslip($this->emp, 'APPROVED', 5);
        $this->payslip($this->emp, 'DRAFT', 6);
        $this->payslip($this->emp, 'REVIEW', 7);
        $this->payslip($this->other, 'LOCKED', 4);

        $res = $this->getJson('/api/v1/me/payslips', $this->h())->assertOk();
        $this->assertCount(2, $res->json());
        $this->assertSame(['APPROVED', 'LOCKED'], collect($res->json())->pluck('payrollRun.status')->sort()->values()->all());
        $line = $res->json('0');
        $this->assertSame(1000.5, $line['grossEarnings']);
        $this->assertSame($this->emp->id, $line['employeeId']);
        $this->assertSame([['code' => 'BASIC', 'amount' => 100]], $line['earningsJson']);
        $this->assertSame(2026, $line['payrollRun']['year']);
        // privileged users get the same own-only view on /me/payslips
        $hrEmp = Fixtures::employee($this->co);
        $this->payslip($hrEmp, 'LOCKED', 4);
        $hr = Fixtures::user($this->co, 'HR', $hrEmp);
        $this->getJson('/api/v1/me/payslips', $this->h($hr))->assertJsonCount(1);
    }

    public function test_reports_links_are_counts_of_own_data(): void
    {
        AttendanceRecord::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'date' => '2026-06-10', 'status' => 'P']);
        AttendanceRecord::create(['company_id' => $this->co->id, 'employee_id' => $this->other->id, 'date' => '2026-06-10', 'status' => 'P']);
        $this->payslip($this->emp, 'LOCKED', 4);
        $this->payslip($this->emp, 'DRAFT', 5);
        DB::table('tickets')->insert(['id' => Cuid::generate(), 'company_id' => $this->co->id, 'ticket_no' => 'T-1', 'requester_id' => $this->emp->id,
            'category' => 'HR', 'subject' => 's', 'description' => 'd', 'updated_at' => '2026-01-01 00:00:00']);

        $res = $this->getJson('/api/v1/me/reports', $this->h())->assertOk();
        $this->assertSame([
            ['key' => 'attendance', 'path' => '/me/attendance', 'count' => 1],
            ['key' => 'leaves', 'path' => '/me/leave/applications', 'count' => 0],
            ['key' => 'payslips', 'path' => '/me/payslips', 'count' => 1],
            ['key' => 'loans', 'path' => '/me/loans', 'count' => 0],
            ['key' => 'tickets', 'path' => '/tickets?mine=1', 'count' => 1],
        ], $res->json('links'));
    }

    public function test_profile_edit_is_always_403(): void
    {
        $msg = 'Employees cannot edit their profile. Contact HR or Super Admin to request changes.';
        $this->patchJson('/api/v1/me/profile', ['personalEmail' => 'a@b.co'], $this->h())->assertStatus(403)->assertJsonPath('message', $msg);
        $this->putJson('/api/v1/me/profile', [], $this->h())->assertStatus(403)->assertJsonPath('message', $msg);
        $sa = Fixtures::user($this->co, 'SUPER_ADMIN');
        $this->patchJson('/api/v1/me/profile', [], $this->h($sa))->assertStatus(403)->assertJsonPath('message', $msg);
    }

    public function test_salary_active_structure_with_components(): void
    {
        $this->getJson('/api/v1/me/salary', $this->h())->assertStatus(404)->assertJsonPath('message', 'No active salary structure');
        $earn = SalaryComponent::create(['company_id' => $this->co->id, 'code' => 'BASIC', 'name' => 'Basic', 'type' => 'EARNING']);
        $old = EmployeeSalaryStructure::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'effective_from' => '2025-01-01', 'ctc_annual' => 1, 'is_active' => true]);
        $s = EmployeeSalaryStructure::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'effective_from' => '2026-01-01', 'ctc_annual' => '600000', 'is_active' => true]);
        EmployeeSalaryLine::create(['structure_id' => $s->id, 'component_id' => $earn->id, 'amount' => '50000']);
        $theirs = EmployeeSalaryStructure::create(['company_id' => $this->co->id, 'employee_id' => $this->other->id, 'effective_from' => '2027-01-01', 'ctc_annual' => 9, 'is_active' => true]);

        $res = $this->getJson('/api/v1/me/salary', $this->h())->assertOk();
        $this->assertSame($s->id, $res->json('id'));
        $this->assertSame(600000, $res->json('ctcAnnual'));
        $this->assertSame('BASIC', $res->json('lines.0.component.code'));
        $this->assertSame(50000, $res->json('lines.0.amount'));
        $this->assertNotSame($theirs->id, $res->json('id'));
        $this->assertNotSame($old->id, $res->json('id'));
    }

    public function test_deposits_and_loans_and_advances(): void
    {
        $this->assertSame(['balance' => 0, 'ledger' => []], $this->getJson('/api/v1/me/deposits', $this->h())->assertOk()->json());

        $esd = fn (Employee $e, float $amt, float $bal, string $at) => DB::table('esd_ledger')->insert(['id' => Cuid::generate(), 'company_id' => $this->co->id,
            'employee_id' => $e->id, 'entry_type' => 'DEPOSIT', 'amount' => $amt, 'balance_after' => $bal, 'year' => 2026, 'created_at' => $at]);
        $esd($this->emp, 100, 100, '2026-01-01 00:00:00');
        $esd($this->emp, 50.5, 150.5, '2026-02-01 00:00:00');
        $esd($this->other, 999, 999, '2026-03-01 00:00:00');
        $dep = $this->getJson('/api/v1/me/deposits', $this->h())->json();
        $this->assertSame(150.5, $dep['balance']);
        $this->assertSame([150.5, 100], array_column($dep['ledger'], 'balanceAfter'));
        $this->assertSame('2026-02-01T00:00:00.000Z', $dep['ledger'][0]['createdAt']);

        $loan = fn (Employee $e, string $type, string $at) => tap(Cuid::generate(), fn ($id) => DB::table('loan_advances')->insert([
            'id' => $id, 'company_id' => $this->co->id, 'employee_id' => $e->id, 'type' => $type, 'amount' => 6000, 'tenure_months' => 2,
            'emi_amount' => 3000, 'outstanding' => 6000, 'status' => 'ACTIVE', 'created_at' => $at, 'updated_at' => $at]));
        $l1 = $loan($this->emp, 'LOAN', '2026-01-01 00:00:00');
        $loan($this->emp, 'LOAN', '2026-02-01 00:00:00');
        $adv = $loan($this->emp, 'ADVANCE', '2026-01-01 00:00:00');
        $loan($this->other, 'LOAN', '2026-01-01 00:00:00');
        foreach ([2, 1] as $no) {
            DB::table('loan_emi_schedules')->insert(['id' => Cuid::generate(), 'loan_advance_id' => $l1, 'installment_no' => $no, 'due_year' => 2026, 'due_month' => $no, 'amount' => 3000]);
        }

        $loans = $this->getJson('/api/v1/me/loans', $this->h())->assertOk()->json();
        $this->assertCount(2, $loans);
        $this->assertSame('LOAN', $loans[0]['type']);
        $this->assertSame(6000, $loans[0]['amount']);
        $this->assertSame(0, $loans[0]['interestRate']);
        $this->assertSame([], $loans[0]['emis']);
        $this->assertSame($l1, $loans[1]['id']);
        $this->assertSame([1, 2], array_column($loans[1]['emis'], 'installmentNo'));
        $this->assertSame(3000, $loans[1]['emis'][0]['amount']);

        $advs = $this->getJson('/api/v1/me/advances', $this->h())->json();
        $this->assertSame([$adv], array_column($advs, 'id'));
    }

    public function test_punch_and_leaves_alias_forward_to_target_routes(): void
    {
        Route::middleware('auth.jwt')->post('api/v1/me/attendance/mark', fn (Request $r) => response()->json(['via' => 'mark', 'method' => $r->input('method')], 201));
        Route::middleware('auth.jwt')->post('api/v1/me/leave/apply', fn (Request $r) => response()->json(['via' => 'apply', 'leaveTypeId' => $r->input('leaveTypeId')], 201));

        $this->postJson('/api/v1/me/attendance/punch', ['method' => 'QR'], $this->h())->assertStatus(201)->assertJson(['via' => 'mark', 'method' => 'QR']);
        $this->postJson('/api/v1/me/leaves', ['leaveTypeId' => 'abc'], $this->h())->assertStatus(201)->assertJson(['via' => 'apply', 'leaveTypeId' => 'abc']);
        $this->postJson('/api/v1/me/leaves', [], ['Accept' => 'application/json'])->assertStatus(401);
    }
}
