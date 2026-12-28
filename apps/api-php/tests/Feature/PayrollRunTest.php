<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeePayrollConfig;
use App\Models\EsdLedgerEntry;
use App\Models\PayrollRun;
use App\Services\Ledger\MonthLedger;
use App\Services\Payroll\PayrollService;
use App\Support\AuthUser;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Fixtures;
use Tests\TestCase;

/**
 * Port of apps/api/src/payroll/payroll.integration.spec.ts and esd-ledger.integration.spec.ts
 * (generate → approve → payslip visibility, ESD ledger = what payslips deducted), plus HTTP-level
 * checks of roles, status codes and JSON shape.
 */
class PayrollRunTest extends TestCase
{
    use DatabaseTransactions;

    private const NO_DEDUCTIONS = [
        'pf' => ['enabled' => false, 'mode' => 'statutory'],
        'tds' => ['enabled' => false, 'mode' => 'statutory'],
        'esi' => ['enabled' => false, 'mode' => 'statutory'],
        'professionalTax' => ['enabled' => false, 'amount' => 0],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        MonthLedger::$todayOverride = '2099-12-31';
    }

    protected function tearDown(): void
    {
        MonthLedger::$todayOverride = null;
        parent::tearDown();
    }

    private function svc(): PayrollService
    {
        return app(PayrollService::class);
    }

    private static function auth(Company $co, array $roles, ?string $employeeId = null, string $id = 'test-user'): AuthUser
    {
        return new AuthUser($id, $co->id, null, null, $id, $roles, $employeeId, [], false, 'ACTIVE');
    }

    private static function config(Company $co, Employee $e, float|int $gross, array $allowances = [], array $deductions = []): void
    {
        EmployeePayrollConfig::create([
            'company_id' => $co->id, 'employee_id' => $e->id, 'gross_monthly' => $gross, 'effective_from' => '2027-01-01',
            'config_json' => [
                'allowances' => ['custom' => []] + $allowances,
                'deductions' => $deductions + self::NO_DEDUCTIONS + ['esd' => ['enabled' => false], 'custom' => []],
            ],
        ]);
    }

    private static function amt(array $items, string $code): mixed
    {
        foreach ($items as $i) {
            if ($i['code'] === $code) {
                return $i['amount'];
            }
        }

        return null;
    }

    private function expectApi(int $status, callable $fn, ?string $message = null): void
    {
        try {
            $fn();
            $this->fail("expected HTTP {$status}");
        } catch (ApiException $e) {
            $this->assertSame($status, $e->getStatusCode());
            if ($message !== null) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function test_generate_approve_and_payslip_visibility(): void
    {
        $co = Fixtures::company();
        $other = Fixtures::company(['name' => 'Other Co']);
        $gross = Fixtures::employee($co, ['first_name' => 'GrossOnly']);
        $basic = Fixtures::employee($co, ['first_name' => 'WithBasic']);
        $lop = Fixtures::employee($co, ['first_name' => 'LopEmp']);
        $outsider = Fixtures::employee($other, ['first_name' => 'Outsider']);
        self::config($co, $gross, 30000);
        self::config($co, $basic, 10000, ['basic' => 15000, 'hra' => 5000]);
        self::config($co, $lop, 30000);
        self::config($other, $outsider, 50000);
        foreach ([3, 4] as $day) {
            AttendanceRecord::create(['company_id' => $co->id, 'employee_id' => $lop->id, 'date' => sprintf('2027-06-%02d', $day), 'status' => 'A']);
        }
        foreach ([$gross, $basic, $lop] as $x) {
            Fixtures::presentAllMonth($co, $x, 2027, 6);
        }
        $hr = self::auth($co, ['HR']);

        // an EMPLOYEE cannot generate or approve
        $e = self::auth($co, ['EMPLOYEE'], $gross->id);
        $this->expectApi(403, fn () => $this->svc()->generate($e, 2027, 6));
        $this->expectApi(403, fn () => $this->svc()->approve($e, 'whatever'));

        $run = $this->svc()->generate($hr, 2027, 6);
        $this->assertSame('REVIEW', $run->status);
        $this->assertCount(3, $run->lines);
        $by = $run->lines->keyBy('employee_id');
        $this->assertFalse($by->has($outsider->id));

        $g = $by[$gross->id];
        $this->assertEquals(30000, self::amt($g->earnings_json, 'SALARY'));
        $this->assertCount(1, $g->earnings_json);
        $this->assertSame('30000.00', (string) $g->gross_earnings);
        $this->assertSame('0.00', (string) $g->total_deductions);
        $this->assertSame('30000.00', (string) $g->net_pay);
        $this->assertEquals(0, $g->lop_days);

        $b = $by[$basic->id];
        $this->assertEquals(10000, self::amt($b->earnings_json, 'SALARY'));
        $this->assertEquals(15000, self::amt($b->earnings_json, 'BASIC'));
        $this->assertEquals(5000, self::amt($b->earnings_json, 'HRA'));
        $this->assertSame('30000.00', (string) $b->gross_earnings);
        $this->assertSame('30000.00', (string) $b->net_pay);

        $l = $by[$lop->id];
        $this->assertEquals(2, $l->lop_days);
        $this->assertEquals(30000, self::amt($l->earnings_json, 'SALARY'));
        $this->assertEquals(2000, self::amt($l->deductions_json, 'LOP'));
        $this->assertSame('28000.00', (string) $l->net_pay);
        foreach ($run->lines as $x) {
            $this->assertTrue($x->gross_earnings->minus($x->total_deductions)->isEqualTo($x->net_pay));
        }

        // default statutory toggles (TDS on) still net gross − deductions
        EmployeePayrollConfig::where('employee_id', $gross->id)->first()->update(['config_json' => ['allowances' => ['custom' => []], 'deductions' => ['custom' => []]]]);
        $run = $this->svc()->generate($hr, 2027, 6);
        $g = $run->lines->firstWhere('employee_id', $gross->id);
        $this->assertEquals(30000, self::amt($g->earnings_json, 'SALARY'));
        $this->assertTrue($g->gross_earnings->minus($g->total_deductions)->isEqualTo($g->net_pay));
        $this->assertTrue($g->net_pay->isGreaterThan(0) && $g->net_pay->isLessThanOrEqualTo(30000));
        $this->assertNotNull($g->statutory_json);

        // invisible to employees while in REVIEW
        $this->assertCount(0, $this->svc()->myPayslips($e));
        $this->expectApi(404, fn () => $this->svc()->myPayslip($e, $g->id), 'Payslip not found');

        // cross-company
        $this->expectApi(404, fn () => $this->svc()->getRun($other->id, $run->id), 'Payroll run not found');
        $this->expectApi(404, fn () => $this->svc()->approve(self::auth($other, ['HR']), $run->id));

        // approve locks; regenerate / re-approve refused
        $locked = $this->svc()->approve($hr, $run->id);
        $this->assertSame('LOCKED', $locked->status);
        $this->assertNotNull($locked->approved_at);
        $this->assertSame($hr->id, $locked->approved_by);
        $this->expectApi(400, fn () => $this->svc()->approve($hr, $run->id), 'Already approved/locked');
        $this->expectApi(400, fn () => $this->svc()->generate($hr, 2027, 6), 'Payroll already approved/locked for this month');

        // the employee sees only their own payslip
        $mine = $this->svc()->myPayslips($e);
        $this->assertCount(1, $mine);
        $this->assertSame($g->id, $mine[0]->id);
        $this->assertSame($gross->id, $this->svc()->myPayslip($e, $g->id)->employee_id);
        $bLine = $locked->lines->firstWhere('employee_id', $basic->id);
        $this->expectApi(404, fn () => $this->svc()->myPayslip($e, $bLine->id));

        // APPROVED (legacy) is visible too
        PayrollRun::where('id', $run->id)->update(['status' => 'APPROVED']);
        $this->assertCount(1, $this->svc()->myPayslips(self::auth($co, ['EMPLOYEE'], $lop->id)));
        PayrollRun::where('id', $run->id)->update(['status' => 'LOCKED']);

        $this->expectApi(403, fn () => $this->svc()->myPayslips(self::auth($co, ['EMPLOYEE'])), 'No employee profile');
    }

    public function test_esd_ledger_matches_payslip_deductions(): void
    {
        $co = Fixtures::company(['name' => 'ESD Co']);
        Settings::put($co->id, 'esd.enabled', true, null, 'esd');
        Settings::put($co->id, 'esd.monthly_amount', 500, null, 'esd');
        $off = Fixtures::employee($co, ['first_name' => 'EsdOff']);
        $on = Fixtures::employee($co, ['first_name' => 'EsdOn']);
        $noConfig = Fixtures::employee($co, ['first_name' => 'NoConfig']);
        self::config($co, $off, 30000, [], ['esd' => ['enabled' => false]]);
        self::config($co, $on, 30000, [], ['esd' => ['enabled' => true, 'amount' => 500, 'type' => 'monthly', 'totalAmount' => 6000, 'deductedToDate' => 0]]);

        $run = $this->svc()->generate(self::auth($co, ['HR']), 2027, 7);
        $esdOf = fn ($id) => self::amt($run->lines->firstWhere('employee_id', $id)->deductions_json, 'ESD') ?? 0;
        $this->assertEquals(0, $esdOf($off->id));
        $this->assertEquals(500, $esdOf($on->id));
        $this->assertEquals(500, $esdOf($noConfig->id));

        $this->svc()->approve(self::auth($co, ['SUPER_ADMIN']), $run->id);
        $deposits = EsdLedgerEntry::where('company_id', $co->id)->where('year', 2027)->where('month', 7)->where('entry_type', 'DEPOSIT')->get();
        $sum = fn ($id) => $deposits->where('employee_id', $id)->reduce(fn ($s, $d) => $s + $d->amount->toFloat(), 0);
        $this->assertEquals(0, $sum($off->id));
        $this->assertEquals(500, $sum($on->id));
        $this->assertEquals(500, $sum($noConfig->id));
        $this->assertCount(2, $deposits);
    }

    public function test_http_roles_shapes_and_mark_paid(): void
    {
        $co = Fixtures::company();
        $emp = Fixtures::employee($co);
        self::config($co, $emp, 25000);
        Fixtures::presentAllMonth($co, $emp, 2027, 8);
        $sa = Fixtures::user($co, 'SUPER_ADMIN');
        $hr = Fixtures::user($co, 'HR');
        $me = Fixtures::user($co, 'EMPLOYEE', $emp);

        $this->postJson('/api/v1/payroll/generate', ['year' => 2027, 'month' => 8], $this->authHeaders($hr))->assertStatus(403)
            ->assertJsonPath('message', 'Forbidden resource');
        $this->postJson('/api/v1/payroll/generate', ['year' => 2027, 'month' => 0, 'x' => 1], $this->authHeaders($sa))->assertStatus(400)
            ->assertJsonPath('message', 'property x should not exist, month must not be less than 1');

        $res = $this->postJson('/api/v1/payroll/generate', ['year' => 2027, 'month' => 8], $this->authHeaders($sa))->assertStatus(201);
        $runId = $res->json('id');
        $res->assertJsonPath('status', 'REVIEW')
            ->assertJsonPath('lines.0.netPay', 25000)
            ->assertJsonPath('lines.0.earningsJson.0', ['code' => 'SALARY', 'name' => 'Salary', 'amount' => 25000])
            ->assertJsonPath('lines.0.employee.employeeCode', $emp->employee_code)
            ->assertJsonPath('lines.0.statutoryJson.financialYear', '2027-28');
        $this->assertSame(['id', 'employeeCode', 'firstName', 'lastName', 'department'], array_keys($res->json('lines.0.employee')));

        $this->getJson('/api/v1/payroll/runs', $this->authHeaders($sa))->assertOk()->assertJsonPath('0._count.lines', 1);
        $lineId = $res->json('lines.0.id');
        $this->postJson("/api/v1/payroll/lines/{$lineId}/paid", [], $this->authHeaders($sa))->assertStatus(400)
            ->assertJsonPath('message', 'Payroll run must be approved/locked before marking paid');
        $this->getJson("/api/v1/payroll/runs/{$runId}/exports/bank", $this->authHeaders($hr))->assertStatus(400)
            ->assertJsonPath('message', 'Exports are available only for APPROVED or LOCKED payroll runs');

        $this->postJson("/api/v1/payroll/runs/{$runId}/approve", [], $this->authHeaders($sa))->assertStatus(201)->assertJsonPath('status', 'LOCKED');
        $this->postJson("/api/v1/payroll/lines/{$lineId}/paid", [], $this->authHeaders($sa))->assertStatus(201)
            ->assertJsonPath('paidAmount', 25000)->assertJsonPath('paidBy', $sa->id);
        $this->postJson("/api/v1/payroll/lines/{$lineId}/paid", [], $this->authHeaders($sa))->assertStatus(400)
            ->assertJsonPath('message', 'Already marked as paid');

        $this->getJson('/api/v1/payroll/my-payslips', $this->authHeaders($me))->assertOk()->assertJsonPath('0.payrollRun.month', 8);
        $slip = $this->getJson("/api/v1/payroll/my-payslips/{$lineId}", $this->authHeaders($me))->assertOk();
        $this->assertSame(['employeeCode', 'firstName', 'lastName'], array_keys($slip->json('employee')));
        $pdf = $this->get("/api/v1/payroll/my-payslips/{$lineId}/pdf", $this->authHeaders($me))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));

        // exports on the locked run (no bank / UAN data → validation lists missing bank)
        $this->getJson("/api/v1/payroll/runs/{$runId}/exports/validation", $this->authHeaders($hr))->assertOk()
            ->assertJsonPath('missingBank.0.employeeCode', $emp->employee_code)->assertJsonPath('missingUan', []);
        $ecr = $this->get("/api/v1/payroll/runs/{$runId}/exports/pf-ecr", $this->authHeaders($hr))->assertOk();
        $this->assertSame('0', $ecr->headers->get('X-Missing-UAN'));
        $this->assertSame('attachment; filename="pf_ecr_2027-08.txt"', $ecr->headers->get('Content-Disposition'));
        $bank = $this->get("/api/v1/payroll/runs/{$runId}/exports/bank", $this->authHeaders($hr))->assertOk();
        $this->assertSame('attachment; filename="bank_transfer_2027-08.csv"', $bank->headers->get('Content-Disposition'));
        $esi = $this->get("/api/v1/payroll/runs/{$runId}/exports/esi", $this->authHeaders($hr))->assertOk();
        $this->assertStringStartsWith('PK', $esi->getContent());
        $this->get('/api/v1/payroll/exports/tds?fy=2027-28&format=csv', $this->authHeaders($hr))->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="tds_form16_24q_data_fy_2027-28.csv"');
        $this->getJson('/api/v1/payroll/exports/tds?fy=2027', $this->authHeaders($hr))->assertStatus(400)
            ->assertJsonPath('message', 'fy must look like 2026-27');

        $this->getJson('/api/v1/payroll/statutory-rules?financialYear=2026-27', $this->authHeaders($hr))->assertOk()
            ->assertJsonPath('source', 'DEFAULT')->assertJsonPath('rules.pf.epsPercent', 8.33)
            ->assertJsonPath('ptStates.1', 'MH');
        $this->getJson('/api/v1/salary/components', $this->authHeaders($sa))->assertOk()->assertJsonPath('0.code', 'BASIC');
    }

    public function test_loans_and_reimbursements(): void
    {
        $co = Fixtures::company();
        $emp = Fixtures::employee($co);
        self::config($co, $emp, 40000);
        $sa = Fixtures::user($co, 'SUPER_ADMIN');
        $hr = Fixtures::user($co, 'HR');
        $me = Fixtures::user($co, 'EMPLOYEE', $emp);

        $loan = $this->postJson('/api/v1/loans', ['type' => 'ADVANCE', 'amount' => 10000, 'tenureMonths' => 3], $this->authHeaders($me))
            ->assertStatus(201)->assertJsonPath('status', 'PENDING')->assertJsonPath('emiAmount', 3333.33)->assertJsonPath('interestRate', 0);
        $id = $loan->json('id');
        $this->getJson('/api/v1/loans/queue', $this->authHeaders($hr))->assertOk()->assertJsonPath('0.id', $id);
        $rev = $this->postJson("/api/v1/loans/{$id}/review", ['status' => 'APPROVED'], $this->authHeaders($hr))->assertStatus(201)
            ->assertJsonPath('status', 'ACTIVE');
        $this->assertSame([3333.33, 3333.33, 3333.34], array_column($rev->json('emis'), 'amount'));
        $this->postJson("/api/v1/loans/{$id}/review", ['status' => 'APPROVED'], $this->authHeaders($hr))->assertStatus(400)->assertJsonPath('message', 'Not pending');

        $first = $rev->json('emis.0');
        $this->postJson('/api/v1/reimbursements', ['category' => 'Bogus', 'amount' => 100], $this->authHeaders($me))->assertStatus(400)
            ->assertJsonPath('message', 'Category must be one of: Travel, Petrol, Internet, Mobile, Medical, Food, Other');
        $claim = $this->postJson('/api/v1/reimbursements', ['category' => 'Travel', 'amount' => 1200.5], $this->authHeaders($me))->assertStatus(201);
        $this->postJson('/api/v1/reimbursements/'.$claim->json('id').'/review', ['status' => 'APPROVED'], $this->authHeaders($sa))
            ->assertStatus(201)->assertJsonPath('status', 'APPROVED');

        // payroll for the first EMI month deducts the EMI and pays the reimbursement; approval recovers
        $run = $this->postJson('/api/v1/payroll/generate', ['year' => $first['dueYear'], 'month' => $first['dueMonth']], $this->authHeaders($sa))->assertStatus(201);
        $line = $run->json('lines.0');
        $this->assertEquals(3333.33, self::amt($line['deductionsJson'], 'LOAN_EMI'));
        $this->assertEquals(1200.5, self::amt($line['earningsJson'], 'REIMB'));
        $this->postJson('/api/v1/payroll/runs/'.$run->json('id').'/approve', [], $this->authHeaders($sa))->assertStatus(201);
        $mine = $this->getJson('/api/v1/loans/mine', $this->authHeaders($me))->assertOk();
        $mine->assertJsonPath('0.outstanding', 6666.67)->assertJsonPath('0.recoveries.0.amount', 3333.33);
        $this->assertNotNull($mine->json('0.emis.0.paidAt'));
        $this->getJson('/api/v1/reimbursements/mine', $this->authHeaders($me))->assertJsonPath('0.status', 'PAID');
        $this->getJson('/api/v1/loans/sheet', $this->authHeaders($hr))->assertOk()
            ->assertJsonPath('0.employee', ['employeeCode' => $emp->employee_code, 'firstName' => $emp->first_name, 'lastName' => null]);
        $this->getJson("/api/v1/esd/{$emp->id}", $this->authHeaders($me))->assertOk()->assertJsonPath('balance', 0);
        $other = Fixtures::employee($co);
        $this->getJson("/api/v1/esd/{$other->id}", $this->authHeaders($me))->assertStatus(403)
            ->assertJsonPath('message', 'You can only view your own ESD balance');
    }

    public function test_salary_structure_and_template(): void
    {
        $co = Fixtures::company();
        $emp = Fixtures::employee($co);
        $sa = Fixtures::user($co, 'SUPER_ADMIN');
        $me = Fixtures::user($co, 'EMPLOYEE', $emp);
        $comps = $this->getJson('/api/v1/salary/components', $this->authHeaders($sa))->json();
        $basicId = collect($comps)->firstWhere('code', 'BASIC')['id'];

        $this->postJson('/api/v1/salary/templates', ['code' => 'T1', 'name' => 'Grade A', 'lines' => [['componentId' => $basicId, 'amount' => 'x']]], $this->authHeaders($sa))
            ->assertStatus(400)->assertJsonPath('message', 'lines.0.amount must be a number conforming to the specified constraints');
        $this->postJson('/api/v1/salary/templates', ['code' => 'T1', 'name' => 'Grade A', 'lines' => [['componentId' => $basicId, 'amount' => 20000]]], $this->authHeaders($sa))
            ->assertStatus(201)->assertJsonPath('lines.0.component.code', 'BASIC');

        $this->getJson("/api/v1/salary/structures/{$emp->id}", $this->authHeaders($me))->assertOk()->assertContent('');
        $this->postJson('/api/v1/salary/structures', ['employeeId' => $emp->id, 'effectiveFrom' => '2027-04-01', 'ctcAnnual' => 240000,
            'lines' => [['componentId' => $basicId, 'amount' => 20000]]], $this->authHeaders($sa))
            ->assertStatus(201)->assertJsonPath('effectiveFrom', '2027-04-01T00:00:00.000Z')->assertJsonPath('ctcAnnual', 240000);
        $this->getJson("/api/v1/salary/structures/{$emp->id}", $this->authHeaders($me))->assertOk()->assertJsonPath('lines.0.amount', 20000);
        $this->getJson('/api/v1/salary/structures/someone-else', $this->authHeaders($me))->assertStatus(403);
        $this->getJson("/api/v1/salary/revisions/{$emp->id}", $this->authHeaders($sa))->assertOk()
            ->assertJsonPath('0.snapshot', [['code' => 'BASIC', 'amount' => 20000]])->assertJsonPath('0.previousCtc', null);

        // structure-based employee (no payroll config): structure lines become the payslip
        $run = $this->postJson('/api/v1/payroll/generate', ['year' => 2027, 'month' => 5], $this->authHeaders($sa))->assertStatus(201);
        $this->assertSame([['code' => 'BASIC', 'name' => 'Basic', 'amount' => 20000]], $run->json('lines.0.earningsJson'));
    }
}
