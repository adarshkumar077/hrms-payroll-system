<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Fixtures;
use Tests\TestCase;

/**
 * Port of leave.integration.spec.ts + endpoint tests. Default chain: step 1 ADMIN (the
 * applicant's reporting manager), step 2 HR; the balance is debited only by the final approval.
 */
class LeaveApprovalChainTest extends TestCase
{
    use DatabaseTransactions;

    private Company $co;

    private Employee $applicant;

    private Employee $manager;

    private Employee $stranger;

    private Employee $hrEmp;

    private User $applicantU;

    private User $managerU;

    private User $strangerU;

    private User $hrU;

    private string $clId;

    private int $seed = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->co = Fixtures::company();
        $this->manager = Fixtures::employee($this->co);
        $this->stranger = Fixtures::employee($this->co);
        $this->hrEmp = Fixtures::employee($this->co);
        $this->applicant = Fixtures::employee($this->co, ['reporting_to_id' => $this->manager->id]);
        $this->applicantU = Fixtures::user($this->co, 'EMPLOYEE', $this->applicant);
        $this->managerU = Fixtures::user($this->co, 'ADMIN', $this->manager);
        $this->strangerU = Fixtures::user($this->co, 'ADMIN', $this->stranger);
        $this->hrU = Fixtures::user($this->co, 'HR', $this->hrEmp);

        $types = $this->getJson('/api/v1/leave/types', $this->authHeaders($this->hrU))->assertOk()->json();
        $this->clId = collect($types)->firstWhere('code', 'CL')['id'];
        LeaveBalance::create(['company_id' => $this->co->id, 'employee_id' => $this->applicant->id, 'leave_type_id' => $this->clId, 'year' => 2027, 'opening' => 5]);
    }

    private function dates(int $days = 1): array
    {
        $day = 1 + ($this->seed += 3);

        return [
            'fromDate' => sprintf('2027-03-%02d', $day),
            'toDate' => sprintf('2027-03-%02d', $day + $days - 1),
        ];
    }

    private function used(): float
    {
        return (float) LeaveBalance::where('employee_id', $this->applicant->id)->where('leave_type_id', $this->clId)->where('year', 2027)->value('used');
    }

    private function apply(int $days = 1): array
    {
        return $this->postJson('/api/v1/me/leave/apply', ['leaveTypeId' => $this->clId, 'reason' => 'x'] + $this->dates($days), $this->authHeaders($this->applicantU))
            ->assertCreated()->json();
    }

    public function test_seeded_types(): void
    {
        $types = $this->getJson('/api/v1/leave/types', $this->authHeaders($this->applicantU))->assertOk()->json();
        // Rules §5: the earned bucket is PL; LWP is the unpaid (ULOB) type.
        $this->assertSame(['CL', 'SL', 'PL', 'CO', 'LWP', 'OTHER'], array_column($types, 'code'));
        $this->assertFalse(collect($types)->firstWhere('code', 'LWP')['isPaid']);
        $this->assertTrue($types[1]['requiresAttachment']);
        $this->postJson('/api/v1/leave/types/seed', [], $this->authHeaders($this->hrU))->assertCreated();
        $this->postJson('/api/v1/leave/types/seed', [], $this->authHeaders($this->applicantU))->assertForbidden();
    }

    public function test_apply_creates_pending_application_with_default_steps_and_no_debit(): void
    {
        $app = $this->apply(2);
        $this->assertSame('PENDING', $app['status']);
        $this->assertSame(2, $app['days']);
        $this->assertSame(1, $app['currentStep']);
        $this->assertSame(['ADMIN', 'HR'], array_column($app['steps'], 'approverRole'));
        $this->assertSame($this->manager->id, $app['steps'][0]['approverId']);
        $this->assertSame(0.0, $this->used());
        $this->assertSame('CL', $app['leaveType']['code']);
        // workflow instance + HR notification were written
        $this->assertDatabaseHas('approval_instances', ['entity_id' => $app['id'], 'status' => 'PENDING']);
        $this->assertDatabaseHas('notifications', ['employee_id' => $this->hrEmp->id, 'category' => 'leave']);
    }

    public function test_chain_advances_and_only_final_approval_debits(): void
    {
        $app = $this->apply(2);
        $h = fn ($u) => $this->authHeaders($u);

        $s1 = $this->postJson("/api/v1/leave/approvals/{$app['id']}/review", ['status' => 'APPROVED'], $h($this->managerU))->assertCreated()->json();
        $this->assertSame('PENDING', $s1['status']);
        $this->assertSame(2, $s1['currentStep']);
        $this->assertSame(0.0, $this->used());

        $final = $this->postJson("/api/v1/leave/approvals/{$app['id']}/review", ['status' => 'APPROVED'], $h($this->hrU))->assertCreated()->json();
        $this->assertSame('APPROVED', $final['status']);
        $this->assertSame(2.0, $this->used());

        $ledger = $this->getJson("/api/v1/employees/{$this->applicant->id}/leave/ledger", $h($this->hrU))->assertOk()->json();
        $this->assertCount(1, $ledger);
        $this->assertSame('DEBIT', $ledger[0]['entryType']);
        $this->assertSame(3, $ledger[0]['balanceAfter']);
        $this->assertSame('CL', $ledger[0]['leaveType']['code']);

        $this->postJson("/api/v1/leave/approvals/{$app['id']}/review", ['status' => 'APPROVED'], $h($this->hrU))
            ->assertStatus(400)->assertJsonPath('message', 'Application is not pending');
        $this->assertSame(2.0, $this->used());
        // workflow mirrored
        $this->assertDatabaseHas('approval_instances', ['entity_id' => $app['id'], 'status' => 'APPROVED']);
    }

    public function test_hr_can_run_the_whole_chain(): void
    {
        $app = $this->apply();
        $h = $this->authHeaders($this->hrU);
        $this->postJson("/api/v1/leave/approvals/{$app['id']}/review", ['status' => 'APPROVED'], $h)->assertCreated();
        $done = $this->postJson("/api/v1/leave/approvals/{$app['id']}/review", ['status' => 'APPROVED'], $h)->assertCreated()->json();
        $this->assertSame('APPROVED', $done['status']);
        $this->assertSame(1.0, $this->used());
    }

    public function test_review_permissions_and_validation(): void
    {
        $app = $this->apply();
        $this->postJson("/api/v1/leave/approvals/{$app['id']}/review", ['status' => 'APPROVED'], $this->authHeaders($this->strangerU))
            ->assertForbidden()->assertJsonPath('message', 'You are not authorized to review this application');
        $this->postJson("/api/v1/leave/approvals/{$app['id']}/review", ['status' => 'APPROVED'], $this->authHeaders($this->applicantU))
            ->assertForbidden()->assertJsonPath('message', 'Forbidden resource');
        $this->postJson("/api/v1/leave/approvals/{$app['id']}/review", ['status' => 'WITHDRAWN'], $this->authHeaders($this->hrU))
            ->assertStatus(400)->assertJsonPath('message', 'status must be APPROVED or REJECTED');
        $this->postJson("/api/v1/leave/approvals/{$app['id']}/review", ['status' => 'NOPE'], $this->authHeaders($this->hrU))
            ->assertStatus(400)->assertJsonPath('message', 'status must be one of the following values: DRAFT, PENDING, APPROVED, REJECTED, CANCELLED, WITHDRAWN');
        $this->postJson('/api/v1/leave/approvals/nope/review', ['status' => 'APPROVED'], $this->authHeaders($this->hrU))
            ->assertNotFound()->assertJsonPath('message', 'Application not found');
    }

    public function test_reject_is_terminal_without_debit(): void
    {
        $app = $this->apply();
        $r = $this->postJson("/api/v1/leave/approvals/{$app['id']}/review", ['status' => 'REJECTED', 'comment' => 'no'], $this->authHeaders($this->managerU))->assertCreated()->json();
        $this->assertSame('REJECTED', $r['status']);
        $this->assertSame(0.0, $this->used());
        $this->postJson("/api/v1/leave/approvals/{$app['id']}/review", ['status' => 'APPROVED'], $this->authHeaders($this->hrU))->assertStatus(400);
        $this->assertDatabaseHas('approval_instances', ['entity_id' => $app['id'], 'status' => 'REJECTED']);
    }

    public function test_withdraw(): void
    {
        $app = $this->apply();
        $this->postJson("/api/v1/leave/approvals/{$app['id']}/review", ['status' => 'APPROVED'], $this->authHeaders($this->managerU))->assertCreated();
        $w = $this->putJson("/api/v1/me/leave/applications/{$app['id']}/withdraw", [], $this->authHeaders($this->applicantU))->assertOk()->json();
        $this->assertSame('WITHDRAWN', $w['status']);
        $this->postJson("/api/v1/leave/approvals/{$app['id']}/review", ['status' => 'APPROVED'], $this->authHeaders($this->hrU))->assertStatus(400);

        $done = $this->apply();
        $h = $this->authHeaders($this->hrU);
        $this->postJson("/api/v1/leave/approvals/{$done['id']}/review", ['status' => 'APPROVED'], $h);
        $this->postJson("/api/v1/leave/approvals/{$done['id']}/review", ['status' => 'APPROVED'], $h);
        // An approved leave that has not started can be withdrawn: the balance is refunded.
        $this->assertSame(1.0, $this->used());
        $this->putJson("/api/v1/me/leave/applications/{$done['id']}/withdraw", [], $this->authHeaders($this->applicantU))
            ->assertOk()->assertJsonPath('status', 'WITHDRAWN');
        $this->assertSame(0.0, $this->used());
        $this->putJson("/api/v1/me/leave/applications/{$done['id']}/withdraw", [], $this->authHeaders($this->applicantU))
            ->assertStatus(400)->assertJsonPath('message', 'Only pending or not-yet-started approved applications can be withdrawn');
    }

    public function test_apply_rules(): void
    {
        $h = $this->authHeaders($this->applicantU);
        $this->postJson('/api/v1/me/leave/apply', ['leaveTypeId' => $this->clId] + $this->dates(10), $h)
            ->assertStatus(400)->assertJsonPath('message', 'Insufficient balance (5 available, 10 requested)');
        $this->postJson('/api/v1/me/leave/apply', ['leaveTypeId' => $this->clId, 'fromDate' => '2027-03-10', 'toDate' => '2027-03-09'], $h)
            ->assertStatus(400)->assertJsonPath('message', 'toDate must be on/after fromDate');
        $this->postJson('/api/v1/me/leave/apply', ['leaveTypeId' => 'zzz'] + $this->dates(), $h)
            ->assertNotFound()->assertJsonPath('message', 'Leave type not found');
        // validation
        $this->postJson('/api/v1/me/leave/apply', ['fromDate' => 'nope', 'toDate' => '2027-01-01', 'extra' => 1], $h)
            ->assertStatus(400)
            ->assertJsonPath('message', 'leaveTypeId must be a string, fromDate must be a valid ISO 8601 date string, property extra should not exist');
        // SL needs an attachment, OTHER a note
        $types = $this->getJson('/api/v1/leave/types', $h)->json();
        $sl = collect($types)->firstWhere('code', 'SL')['id'];
        $other = collect($types)->firstWhere('code', 'OTHER')['id'];
        $this->postJson('/api/v1/me/leave/apply', ['leaveTypeId' => $sl] + $this->dates(), $h)
            ->assertStatus(400)->assertJsonPath('message', 'Attachment required for this leave type');
        $this->postJson('/api/v1/me/leave/apply', ['leaveTypeId' => $other] + $this->dates(), $h)
            ->assertStatus(400)->assertJsonPath('message', 'Please describe the leave type (Other)');
        // half day
        $half = $this->postJson('/api/v1/me/leave/apply', ['leaveTypeId' => $this->clId, 'isHalfDay' => true, 'halfDaySession' => 'FIRST'] + $this->dates(), $h)->assertCreated()->json();
        $this->assertSame(0.5, $half['days']);
        // no profile
        $noProfile = Fixtures::user($this->co, 'EMPLOYEE');
        $this->postJson('/api/v1/me/leave/apply', ['leaveTypeId' => $this->clId] + $this->dates(), $this->authHeaders($noProfile))
            ->assertForbidden()->assertJsonPath('message', 'No employee profile');
    }

    public function test_earned_leave_is_locked_during_probation(): void
    {
        $h = $this->authHeaders($this->applicantU);
        $el = collect($this->getJson('/api/v1/leave/types', $h)->json())->firstWhere('code', 'PL')['id'];
        $this->applicant->update(['joined_at' => now('UTC')->subMonths(2)]);
        $this->postJson('/api/v1/me/leave/apply', ['leaveTypeId' => $el] + $this->dates(), $h)
            ->assertStatus(400)->assertJsonPath('message', 'Paid Leave (PL) is locked until 6 months of service (currently 2/6).');
    }

    public function test_idor_and_cross_company(): void
    {
        $app = $this->apply();
        $other = Fixtures::user($this->co, 'EMPLOYEE', Fixtures::employee($this->co));
        $this->putJson("/api/v1/me/leave/applications/{$app['id']}/withdraw", [], $this->authHeaders($other))->assertNotFound();
        $this->assertSame([], $this->getJson('/api/v1/me/leave/applications', $this->authHeaders($other))->assertOk()->json());
        $mine = $this->getJson('/api/v1/me/leave/applications', $this->authHeaders($this->applicantU))->assertOk()->json();
        $this->assertSame($app['id'], $mine[0]['id']);
        $this->assertSame('ADMIN', $mine[0]['steps'][0]['approverRole']);

        $co2 = Fixtures::company(['name' => 'Other']);
        $hr2 = Fixtures::user($co2, 'HR', Fixtures::employee($co2));
        $this->postJson("/api/v1/leave/approvals/{$app['id']}/review", ['status' => 'APPROVED'], $this->authHeaders($hr2))->assertNotFound();
    }

    public function test_approval_queue_scoping(): void
    {
        $app = $this->apply();
        $hr = $this->getJson('/api/v1/leave/approvals', $this->authHeaders($this->hrU))->assertOk()->json();
        $this->assertSame($app['id'], $hr[0]['id']);
        $this->assertSame($this->applicant->employee_code, $hr[0]['employee']['employeeCode']);
        $mgr = $this->getJson('/api/v1/leave/approvals', $this->authHeaders($this->managerU))->assertOk()->json();
        $this->assertCount(1, $mgr);
        $this->assertSame([], $this->getJson('/api/v1/leave/approvals', $this->authHeaders($this->strangerU))->assertOk()->json());
        $this->getJson('/api/v1/leave/approvals', $this->authHeaders($this->applicantU))->assertForbidden();
    }

    public function test_balances_adjust_encash_accrual_carry_forward(): void
    {
        $hr = $this->authHeaders($this->hrU);
        $bal = $this->getJson("/api/v1/employees/{$this->applicant->id}/leave/balances?year=2027", $hr)->assertOk()->json();
        $this->assertCount(6, $bal);
        $cl = collect($bal)->firstWhere('leaveType.code', 'CL');
        $this->assertSame(5, $cl['available']);
        $this->getJson('/api/v1/employees/nope/leave/balances', $hr)->assertNotFound()->assertJsonPath('message', 'Employee not found');
        $this->getJson("/api/v1/employees/{$this->applicant->id}/leave/balances", $this->authHeaders($this->applicantU))->assertForbidden();
        $this->assertCount(6, $this->getJson('/api/v1/me/leave/balances?year=2027', $this->authHeaders($this->applicantU))->assertOk()->json());

        $year = (int) now('Asia/Kolkata')->year;
        $adj = $this->postJson('/api/v1/leave/adjust', ['employeeId' => $this->applicant->id, 'leaveTypeId' => $this->clId, 'days' => 2.5, 'note' => 'bonus'], $hr)->assertCreated()->json();
        $this->assertSame(2.5, $adj['available']);
        $this->assertSame($year, $adj['year']);
        $this->postJson('/api/v1/leave/adjust', ['employeeId' => $this->applicant->id, 'leaveTypeId' => $this->clId, 'days' => 1], $this->authHeaders($this->applicantU))->assertForbidden();
        $this->postJson('/api/v1/leave/adjust', ['employeeId' => $this->applicant->id, 'days' => 'x'], $hr)->assertStatus(400)
            ->assertJsonPath('message', 'leaveTypeId must be a string, days must be a number conforming to the specified constraints');

        $enc = $this->postJson("/api/v1/leave/encash/{$this->applicant->id}", ['leaveTypeId' => $this->clId, 'days' => 1], $hr)->assertCreated()->json();
        $this->assertSame(1.5, $enc['available']);
        $this->postJson("/api/v1/leave/encash/{$this->applicant->id}", ['leaveTypeId' => $this->clId, 'days' => 10], $hr)->assertStatus(400)->assertJsonPath('message', 'Insufficient balance');
        $this->postJson("/api/v1/leave/encash/{$this->applicant->id}", ['leaveTypeId' => $this->clId, 'days' => 0.1], $hr)->assertStatus(400)->assertJsonPath('message', 'days must not be less than 0.5');

        // accrual: probation (joined 2026-01-01 => 7+ months ago) -> monthly credit of 1
        $acc = $this->postJson('/api/v1/leave/accrual/run', [], $hr)->assertCreated()->json();
        $this->assertNotEmpty($acc['asOf']);
        $this->assertNotEmpty($acc['results']);
        $this->postJson('/api/v1/leave/accrual/run', [], $this->authHeaders($this->applicantU))->assertForbidden();

        // carry-forward from the year before: nothing there -> moved 0
        $cf = $this->postJson('/api/v1/leave/carry-forward/run?fromYear=2027', [], $hr)->assertCreated()->json();
        $this->assertSame(['fromYear' => 2027, 'toYear' => 2028, 'moved' => 0, 'maxCf' => 12], $cf);

        $sheet = $this->getJson('/api/v1/leave/balance-sheet?year=2027', $hr)->assertOk()->json();
        $this->assertSame(2027, $sheet['year']);
        $this->assertNotEmpty($sheet['sheet'][0]['balances']);
        $this->getJson('/api/v1/leave/balance-sheet', $this->authHeaders($this->applicantU))->assertForbidden();
    }

    public function test_carry_forward_moves_unused_el(): void
    {
        $hr = $this->authHeaders($this->hrU);
        $el = collect($this->getJson('/api/v1/leave/types', $hr)->json())->firstWhere('code', 'PL')['id'];
        LeaveBalance::create(['company_id' => $this->co->id, 'employee_id' => $this->applicant->id, 'leave_type_id' => $el, 'year' => 2026, 'opening' => 20]);
        $cf = $this->postJson('/api/v1/leave/carry-forward/run?fromYear=2026', [], $hr)->assertCreated()->json();
        $this->assertSame(1, $cf['moved']);
        $this->assertSame(12.0, (float) LeaveBalance::where('employee_id', $this->applicant->id)->where('leave_type_id', $el)->where('year', 2027)->value('carried_forward'));
    }

    public function test_calendar_scoping(): void
    {
        $app = $this->apply();
        $q = '?from=2027-03-01&to=2027-03-31';
        $hr = $this->getJson('/api/v1/leave/calendar'.$q.'&status=PENDING&search='.$this->applicant->employee_code, $this->authHeaders($this->hrU))->assertOk()->json();
        $this->assertSame($app['id'], $hr[0]['id']);
        $this->assertSame($this->applicant->employee_code, $hr[0]['employee']['employeeCode']);
        $mine = $this->getJson('/api/v1/leave/calendar'.$q, $this->authHeaders($this->applicantU))->assertOk()->json();
        $this->assertCount(1, $mine);
        $this->getJson('/api/v1/leave/calendar'.$q.'&employeeId='.$this->manager->id, $this->authHeaders($this->applicantU))
            ->assertForbidden()->assertJsonPath('message', 'You can only view your own leave calendar');
        $this->getJson('/api/v1/leave/calendar'.$q, $this->authHeaders(Fixtures::user($this->co, 'EMPLOYEE')))
            ->assertForbidden()->assertJsonPath('message', 'No employee profile linked');
        $this->assertSame([], $this->getJson('/api/v1/leave/calendar?from=2028-01-01&to=2028-02-01', $this->authHeaders($this->hrU))->assertOk()->json());
    }
}
