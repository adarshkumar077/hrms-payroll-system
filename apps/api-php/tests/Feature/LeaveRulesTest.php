<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\Leave\LeaveService;
use App\Support\Cuid;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fixtures;
use Tests\TestCase;

/** Paid leave (PL) rules approved in December 2026 (docs/ATTENDANCE-PAYROLL-RULES.md §5). */
class LeaveRulesTest extends TestCase
{
    use DatabaseTransactions;

    private Company $co;

    private Employee $emp;

    private User $empU;

    private User $hrU;

    private string $plId;

    private string $lwpId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->co = Fixtures::company();
        $this->emp = Fixtures::employee($this->co, ['joined_at' => '2025-01-01 00:00:00']);
        $this->empU = Fixtures::user($this->co, 'EMPLOYEE', $this->emp);
        $this->hrU = Fixtures::user($this->co, 'HR', Fixtures::employee($this->co));
        $types = collect(app(LeaveService::class)->ensureDefaultTypes($this->co->id));
        $this->plId = $types->firstWhere('code', 'PL')->id;
        $this->lwpId = $types->firstWhere('code', 'LWP')->id;
        LeaveBalance::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'leave_type_id' => $this->plId, 'year' => 2027, 'opening' => 10]);
    }

    private function apply(string $typeId, string $from, ?string $to = null)
    {
        return $this->postJson('/api/v1/me/leave/apply', ['leaveTypeId' => $typeId, 'fromDate' => $from, 'toDate' => $to ?? $from, 'reason' => 'x'],
            $this->authHeaders($this->empU));
    }

    private function approve(string $id)
    {
        $h = $this->authHeaders($this->hrU);
        $this->postJson("/api/v1/leave/approvals/{$id}/review", ['status' => 'APPROVED'], $h)->assertCreated();

        return $this->postJson("/api/v1/leave/approvals/{$id}/review", ['status' => 'APPROVED'], $h);
    }

    private function dayStatus(string $date): ?string
    {
        return AttendanceRecord::where('employee_id', $this->emp->id)->where('date', $date)->value('status');
    }

    public function test_legacy_el_becomes_pl_keeping_balances(): void
    {
        $co = Fixtures::company();
        $el = LeaveType::create(['company_id' => $co->id, 'code' => 'EL', 'name' => 'Earned Leave']);
        $e = Fixtures::employee($co);
        LeaveBalance::create(['company_id' => $co->id, 'employee_id' => $e->id, 'leave_type_id' => $el->id, 'year' => 2026, 'opening' => 4]);
        $types = app(LeaveService::class)->ensureDefaultTypes($co->id);
        $pl = $types->firstWhere('code', 'PL');
        $this->assertSame($el->id, $pl->id);
        $this->assertSame('Paid Leave', $pl->name);
        $this->assertNull($types->firstWhere('code', 'EL'));
        $this->assertFalse($types->firstWhere('code', 'LWP')->is_paid);
        $this->assertSame('Leave Without Pay (ULOB)', $types->firstWhere('code', 'LWP')->name);
        $this->assertSame(4.0, (float) LeaveBalance::where('employee_id', $e->id)->where('leave_type_id', $pl->id)->value('opening'));
    }

    public function test_accrual_after_six_completed_months_then_monthly_and_idempotent(): void
    {
        $svc = app(LeaveService::class);
        $co = Fixtures::company();
        $svc->ensureDefaultTypes($co->id);
        $e = Fixtures::employee($co, ['joined_at' => '2026-01-15 00:00:00']);
        $pl = LeaveType::where('company_id', $co->id)->where('code', 'PL')->value('id');
        $credit = fn (string $asOf) => collect($svc->runMonthlyAccrual($co->id, CarbonImmutable::parse($asOf))['results'])->firstWhere('employeeId', $e->id)['credit'];
        $accrued = fn () => (float) LeaveBalance::where('employee_id', $e->id)->where('leave_type_id', $pl)->where('year', 2026)->value('accrued');

        $this->assertSame(0, $credit('2026-07-01T00:00:00Z'));   // 5 completed months
        $this->assertSame(6, $credit('2026-08-01T00:00:00Z'));   // 6 completed → 6 PL
        $this->assertSame(0, $credit('2026-08-20T00:00:00Z'));   // same month again: skipped
        $this->assertSame(1, $credit('2026-09-01T00:00:00Z'));   // then +1 a month
        $this->assertSame(1, $credit('2026-10-01T00:00:00Z'));
        $this->assertSame(8.0, $accrued());
        $this->assertSame(3, DB::table('leave_ledger')->where('employee_id', $e->id)->where('entry_type', 'ACCRUAL')->count());
        $this->assertSame(['2026-08', '2026-09', '2026-10'], DB::table('leave_ledger')->where('employee_id', $e->id)->orderBy('period')->pluck('period')->all());

        // the manual endpoint is idempotent too
        $hr = $this->authHeaders(Fixtures::user($co, 'HR'));
        $this->postJson('/api/v1/leave/accrual/run', [], $hr)->assertCreated();
        $before = DB::table('leave_ledger')->where('company_id', $co->id)->count();
        $r = $this->postJson('/api/v1/leave/accrual/run', [], $hr)->assertCreated()->json();
        $this->assertSame($before, DB::table('leave_ledger')->where('company_id', $co->id)->count());
        $this->assertTrue(collect($r['results'])->firstWhere('employeeId', $e->id)['skipped']);
    }

    public function test_only_one_pl_day_per_calendar_month(): void
    {
        $first = $this->apply($this->plId, '2027-03-02')->assertCreated()->json();
        $this->apply($this->plId, '2027-03-09')->assertStatus(400)
            ->assertJsonPath('message', 'Only 1 Paid Leave (PL) day can be taken per calendar month (March 2027 would have 2).');
        $this->apply($this->plId, '2027-04-06', '2027-04-07')->assertStatus(400);
        $this->apply($this->plId, '2027-04-06')->assertCreated();

        // approval re-checks: a second PL sneaked in for March cannot be approved once one is approved
        $this->approve($first['id'])->assertCreated();
        $sneaked = LeaveApplication::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'leave_type_id' => $this->plId,
            'from_date' => '2027-03-16', 'to_date' => '2027-03-16', 'days' => 1, 'status' => 'PENDING', 'current_step' => 1]);
        DB::table('leave_approval_steps')->insert(['id' => Cuid::generate(), 'application_id' => $sneaked->id, 'step_order' => 1,
            'approver_role' => 'HR', 'status' => 'PENDING']);
        $this->postJson("/api/v1/leave/approvals/{$sneaked->id}/review", ['status' => 'APPROVED'], $this->authHeaders($this->hrU))
            ->assertStatus(400)->assertJsonPath('message', 'Only 1 Paid Leave (PL) day can be taken per calendar month (March 2027 would have 2).');
    }

    public function test_approval_writes_pl_and_ulob_rows_and_cancel_removes_them(): void
    {
        // Thu 4 Mar 2027 worked, Fri 5 set by HR, Sun 7 weekly off
        AttendanceRecord::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'date' => '2027-03-04', 'status' => 'P',
            'check_in_at' => '2027-03-04 04:30:00']);
        AttendanceRecord::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'date' => '2027-03-05', 'status' => 'OD',
            'status_override' => true]);
        $lwp = $this->apply($this->lwpId, '2027-03-03', '2027-03-08')->assertCreated()->json(); // unpaid: no balance needed
        $this->approve($lwp['id'])->assertCreated()->assertJsonPath('status', 'APPROVED');
        $this->assertSame(['ULOB', 'P', 'OD', 'ULOB', null, 'ULOB'],
            array_map(fn ($d) => $this->dayStatus($d), ['2027-03-03', '2027-03-04', '2027-03-05', '2027-03-06', '2027-03-07', '2027-03-08']));
        $this->assertSame(3, AttendanceRecord::where('leave_application_id', $lwp['id'])->count());

        $pl = $this->apply($this->plId, '2027-03-10')->assertCreated()->json();
        $this->approve($pl['id'])->assertCreated();
        $this->assertSame('PL', $this->dayStatus('2027-03-10'));
        $this->assertSame(1.0, (float) LeaveBalance::where('employee_id', $this->emp->id)->where('leave_type_id', $this->plId)->where('year', 2027)->value('used'));

        // employee withdraws the future approved PL: row removed, balance refunded
        $this->putJson("/api/v1/me/leave/applications/{$pl['id']}/withdraw", [], $this->authHeaders($this->empU))->assertOk()->assertJsonPath('status', 'WITHDRAWN');
        $this->assertNull($this->dayStatus('2027-03-10'));
        $this->assertSame(0.0, (float) LeaveBalance::where('employee_id', $this->emp->id)->where('leave_type_id', $this->plId)->where('year', 2027)->value('used'));

        // HR edits one ULOB day, then cancels the leave: the edited day stays, untouched ones go
        $this->putJson("/api/v1/attendance/{$this->emp->id}/2027-03-08", ['status' => 'A'], $this->authHeaders($this->hrU))->assertOk();
        $this->postJson("/api/v1/leave/applications/{$lwp['id']}/cancel", ['comment' => 'wrong dates'], $this->authHeaders($this->hrU))
            ->assertCreated()->assertJsonPath('status', 'CANCELLED');
        $this->assertNull($this->dayStatus('2027-03-03'));
        $this->assertNull($this->dayStatus('2027-03-06'));
        $this->assertSame('A', $this->dayStatus('2027-03-08'));
        $this->assertSame('OD', $this->dayStatus('2027-03-05'));
        $this->assertSame(0, AttendanceRecord::where('leave_application_id', $lwp['id'])->count());
        $this->assertDatabaseHas('attendance_audit_logs', ['employee_id' => $this->emp->id, 'action' => 'LEAVE_REVERTED']);
        $this->postJson("/api/v1/leave/applications/{$lwp['id']}/cancel", [], $this->authHeaders($this->empU))->assertForbidden();
    }

    public function test_payroll_lock_blocks_leave_in_that_month(): void
    {
        $pl = $this->apply($this->plId, '2027-03-10')->assertCreated()->json();
        DB::table('payroll_runs')->insert(['id' => Cuid::generate(), 'company_id' => $this->co->id, 'year' => 2027, 'month' => 3,
            'status' => 'APPROVED', 'updated_at' => now('UTC')]);
        $this->postJson("/api/v1/leave/approvals/{$pl['id']}/review", ['status' => 'APPROVED'], $this->authHeaders($this->hrU))
            ->assertStatus(409)->assertJsonPath('message', 'Payroll for March 2027 is approved/locked; attendance can no longer be changed');
        $this->apply($this->lwpId, '2027-03-12')->assertStatus(409);
        $this->assertNull($this->dayStatus('2027-03-10'));
    }
}
