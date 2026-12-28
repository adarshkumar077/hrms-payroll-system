<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\EmployeePayrollConfig;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Fixtures;
use Tests\TestCase;

/** Ports employee-scope.integration.spec.ts (IDOR / scope) + endpoint behaviour of employee-payroll.service.ts. */
class EmployeePayrollTest extends TestCase
{
    use DatabaseTransactions;

    private function body(array $over = []): array
    {
        return array_merge([
            'grossMonthly' => 40000, 'effectiveFrom' => '2027-02-01',
            'allowances' => ['basic' => 20000], 'deductions' => ['pf' => ['enabled' => true], 'esd' => ['enabled' => true]],
        ], $over);
    }

    private function ctx(): array
    {
        $co = Fixtures::company();
        $alice = Fixtures::employee($co);
        $bob = Fixtures::employee($co);
        foreach ([$alice, $bob] as $e) {
            EmployeePayrollConfig::create([
                'company_id' => $co->id, 'employee_id' => $e->id, 'gross_monthly' => 40000, 'effective_from' => '2027-01-01',
                'config_json' => ['allowances' => ['custom' => []], 'deductions' => ['custom' => []]],
            ]);
        }

        return [$co, $alice, $bob, Fixtures::user($co, 'EMPLOYEE', $alice), Fixtures::user($co, 'HR'), Fixtures::user($co, 'ADMIN')];
    }

    public function test_employee_reads_own_config_but_not_others(): void
    {
        [$co, $alice, $bob, $aliceUser, $hr, $admin] = $this->ctx();
        $h = $this->authHeaders($aliceUser);
        $r = $this->getJson("/api/v1/employees/{$alice->id}/payroll-config", $h)->assertOk();
        $r->assertJsonPath('employeeId', $alice->id)->assertJsonPath('grossMonthly', 40000)->assertJsonPath('taxRegime', 'NEW')->assertJsonPath('ptState', 'NONE')
            ->assertJsonPath('config.deductions.tds.mode', 'statutory')->assertJsonPath('preview.netSalary', 40000)->assertJsonPath('effectiveFrom', '2027-01-01T00:00:00.000Z');
        $this->getJson("/api/v1/employees/{$bob->id}/payroll-config", $h)->assertStatus(403)->assertJsonPath('message', 'Forbidden');
        $this->getJson("/api/v1/employees/{$bob->id}/payroll-history", $h)->assertStatus(403);
        $this->getJson("/api/v1/employees/{$bob->id}/salary-tracker", $h)->assertStatus(403);
        foreach ([$hr, $admin] as $u) {
            $this->getJson("/api/v1/employees/{$bob->id}/payroll-config", $this->authHeaders($u))->assertOk();
            $this->getJson("/api/v1/employees/{$bob->id}/payroll-history", $this->authHeaders($u))->assertOk()->assertJsonCount(0);
        }
    }

    public function test_default_config_when_none_saved_and_tenant_isolation(): void
    {
        [$co, $alice, $bob, $aliceUser, $hr] = $this->ctx();
        $fresh = Fixtures::employee($co);
        $this->getJson("/api/v1/employees/{$fresh->id}/payroll-config", $this->authHeaders($hr))->assertOk()
            ->assertJsonPath('grossMonthly', 0)->assertJsonPath('dailySalary', null)->assertJsonPath('salaryType', 'MONTHLY')->assertJsonPath('workingDays', 30)
            ->assertJsonPath('config.deductions.esd.amount', 500);
        $outsider = Fixtures::employee(Fixtures::company());
        $h = $this->authHeaders($hr);
        foreach (['payroll-config', 'payroll-history', 'salary-tracker'] as $p) {
            $this->getJson("/api/v1/employees/{$outsider->id}/$p", $h)->assertStatus(404)->assertJsonPath('message', 'Employee not found');
        }
    }

    public function test_put_requires_hr_and_validates(): void
    {
        [$co, $alice, $bob, $aliceUser, $hr, $admin] = $this->ctx();
        $this->putJson("/api/v1/employees/{$alice->id}/payroll-config", $this->body(), $this->authHeaders($aliceUser))->assertStatus(403);
        $this->putJson("/api/v1/employees/{$alice->id}/payroll-config", $this->body(), $this->authHeaders($admin))->assertStatus(403);
        $this->postJson("/api/v1/employees/{$alice->id}/payroll-config/preview", $this->body(), $this->authHeaders($admin))->assertStatus(403);
        $h = $this->authHeaders($hr);
        $this->putJson("/api/v1/employees/{$alice->id}/payroll-config", ['grossMonthly' => -1], $h)->assertStatus(400)
            ->assertJsonPath('message', 'grossMonthly must not be less than 0, effectiveFrom must be a valid ISO 8601 date string, allowances must be an object, deductions must be an object');
        $this->putJson("/api/v1/employees/{$alice->id}/payroll-config", $this->body(['ptState' => 'XX', 'extra' => 1, 'allowances' => ['basic' => 'a']]), $h)->assertStatus(400)
            ->assertJsonPath('message', 'property extra should not exist, allowances.basic must be a number conforming to the specified constraints, ptState must be one of the following values: NONE, MH, KA, WB, TN, TS, AP, GJ');
    }

    public function test_upsert_computes_preview_and_updates_tax_fields(): void
    {
        [$co, $alice, $bob, $aliceUser, $hr] = $this->ctx();
        $h = $this->authHeaders($hr);
        $r = $this->putJson("/api/v1/employees/{$alice->id}/payroll-config", $this->body(['taxRegime' => 'OLD', 'ptState' => 'KA', 'oldRegimeDeclaredDeductions' => 150000]), $h)->assertOk();
        $r->assertJsonPath('grossMonthly', 40000)->assertJsonPath('dailySalary', 1428.57)->assertJsonPath('workingDays', 28)
            ->assertJsonPath('effectiveFrom', '2027-02-01T00:00:00.000Z')->assertJsonPath('taxRegime', 'OLD')->assertJsonPath('ptState', 'KA')
            ->assertJsonPath('oldRegimeDeclaredDeductions', 150000)->assertJsonPath('config.deductions.pf.enabled', true)
            ->assertJsonPath('preview.pf', 1800)->assertJsonPath('preview.esd', 500)->assertJsonPath('preview.employerPfEps', 1250)->assertJsonPath('preview.employerPfEpf', 550)
            ->assertJsonPath('preview.professionalTax', 200)->assertJsonPath('preview.statutory.taxRegime', 'OLD');
        $this->assertDatabaseHas('employees', ['id' => $alice->id, 'tax_regime' => 'OLD', 'pt_state' => 'KA']);
        $this->assertSame(1, EmployeePayrollConfig::where('employee_id', $alice->id)->count());
        // the saved config is what GET now returns
        $this->getJson("/api/v1/employees/{$alice->id}/payroll-config", $h)->assertJsonPath('config.deductions.esd.enabled', true)->assertJsonPath('preview.pf', 1800);
        // NONE clears the PT state
        $this->putJson("/api/v1/employees/{$alice->id}/payroll-config", $this->body(['ptState' => 'NONE']), $h)->assertOk()->assertJsonPath('ptState', 'NONE');
        $this->assertDatabaseHas('employees', ['id' => $alice->id, 'pt_state' => null]);
    }

    public function test_preview_writes_nothing(): void
    {
        [$co, $alice, $bob, $aliceUser, $hr] = $this->ctx();
        $r = $this->postJson("/api/v1/employees/{$alice->id}/payroll-config/preview", $this->body(['taxRegime' => 'NEW']), $this->authHeaders($hr))->assertStatus(201);
        $r->assertJsonPath('pf', 1800)->assertJsonPath('totalDeductions', 2300)->assertJsonPath('netSalary', 57700)->assertJsonPath('statutory.financialYear', fn ($v) => (bool) preg_match('/^\d{4}-\d{2}$/', $v));
        $this->assertSame(40000.0, (float) EmployeePayrollConfig::where('employee_id', $alice->id)->first()->gross_monthly->toFloat());
    }

    public function test_tds_slab_engine_for_high_salary(): void
    {
        [$co, $alice, $bob, $aliceUser, $hr] = $this->ctx();
        // 200000/month = 2,400,000 p.a.: new regime taxable 2,325,000
        $r = $this->postJson("/api/v1/employees/{$alice->id}/payroll-config/preview", [
            'grossMonthly' => 200000, 'effectiveFrom' => '2027-04-01', 'allowances' => new \stdClass, 'deductions' => new \stdClass,
        ], $this->authHeaders($hr))->assertStatus(201);
        // slab tax: 0 + 20k + 40k + 60k + 80k + 25%*(2325000-2000000)=81250 = 281250; cess 4% = 11250 => 292500 / 12 = 24375
        $r->assertJsonPath('statutory.tds.annualTax', 292500)->assertJsonPath('tds', 24375)->assertJsonPath('netSalary', 175625);
    }

    public function test_payroll_history_hides_unapproved_runs_from_employees(): void
    {
        [$co, $alice, $bob, $aliceUser, $hr] = $this->ctx();
        $mk = function (int $month, string $status) use ($co, $alice) {
            $run = PayrollRun::create(['company_id' => $co->id, 'year' => 2027, 'month' => $month, 'status' => $status]);

            return PayrollLine::create([
                'payroll_run_id' => $run->id, 'company_id' => $co->id, 'employee_id' => $alice->id,
                'earnings_json' => [['code' => 'BASIC', 'name' => 'Basic', 'amount' => 40000]],
                'deductions_json' => [['code' => 'PF', 'name' => 'PF', 'amount' => 1800], ['code' => 'ESD', 'name' => 'ESD', 'amount' => 500], ['code' => 'MISC', 'name' => 'Misc', 'amount' => 70.5]],
                'gross_earnings' => 40000, 'total_deductions' => 2370.5, 'net_pay' => 37629.5, 'attendance_days' => 28, 'lop_days' => 2,
            ]);
        };
        $mk(7, 'REVIEW');
        $mk(8, 'APPROVED');
        $mk(9, 'LOCKED');
        $emp = $this->getJson("/api/v1/employees/{$alice->id}/payroll-history", $this->authHeaders($aliceUser))->assertOk();
        $this->assertSame([9, 8], array_column($emp->json(), 'month'));
        $emp->assertJsonPath('0.pf', 1800)->assertJsonPath('0.deposit', 500)->assertJsonPath('0.otherDeductions', 70.5)->assertJsonPath('0.netSalary', 37629.5)
            ->assertJsonPath('0.status', 'LOCKED')->assertJsonPath('0.absentDays', 2)->assertJsonPath('0.paidAt', null);
        $this->assertSame([9, 8, 7], array_column($this->getJson("/api/v1/employees/{$alice->id}/payroll-history", $this->authHeaders($hr))->json(), 'month'));
    }

    public function test_salary_tracker_for_self_and_hr(): void
    {
        [$co, $alice, $bob, $aliceUser, $hr] = $this->ctx();
        foreach ([['2027-01-04', 'P'], ['2027-01-05', 'A'], ['2027-01-06', 'HD'], ['2027-01-07', 'L'], ['2027-01-10', 'WO']] as [$d, $s]) {
            AttendanceRecord::create(['company_id' => $co->id, 'employee_id' => $alice->id, 'date' => $d, 'status' => $s]);
        }
        $r = $this->getJson('/api/v1/me/salary-tracker?year=2027&month=1', $this->authHeaders($aliceUser))->assertOk();
        // 40000 / 31 days = 1290.32
        $r->assertJsonPath('workingDays', 31)->assertJsonPath('presentDays', 2)->assertJsonPath('absentDays', 1)->assertJsonPath('halfDays', 1)->assertJsonPath('lateMarks', 1)
            ->assertJsonPath('weekOffs', 1)->assertJsonPath('daily.0.dayName', 'Monday')->assertJsonPath('daily.0.dailySalary', 1290.32)
            ->assertJsonPath('daily.1.dailyEarning', -1290.32)->assertJsonPath('daily.2.dailyEarning', 645.16)->assertJsonPath('daily.0.color', 'green')
            ->assertJsonPath('currentGrossEarnings', 2580.65)->assertJsonPath('config.employeeId', $alice->id);
        $this->assertSame(2, count(array_filter($r->json('daily'), fn ($d) => $d['color'] === 'green')));
        $this->getJson("/api/v1/employees/{$alice->id}/salary-tracker?year=2027&month=1", $this->authHeaders($hr))->assertOk()->assertJsonPath('presentDays', 2);
        $this->getJson('/api/v1/me/salary-tracker', $this->authHeaders($hr))->assertStatus(403)->assertJsonPath('message', 'No employee profile');
    }
}
