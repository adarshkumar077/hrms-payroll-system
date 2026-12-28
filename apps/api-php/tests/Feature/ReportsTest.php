<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeSalaryLine;
use App\Models\EmployeeSalaryStructure;
use App\Models\LeaveApplication;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\SalaryComponent;
use App\Models\User;
use App\Services\Reports\ExportEngine;
use App\Services\Reports\ReportMailer;
use App\Support\Cuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\Fixtures;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    use DatabaseTransactions;

    private Company $co;

    private Employee $emp;

    private User $hr;

    private User $admin;

    private User $sa;

    private User $ess;

    protected function setUp(): void
    {
        parent::setUp();
        $this->co = Fixtures::company();
        $this->emp = Fixtures::employee($this->co, ['employee_code' => 'R001', 'first_name' => 'Asha', 'last_name' => 'Rao', 'department' => 'Eng', 'email' => 'asha@example.test', 'status' => 'ACTIVE']);
        $this->hr = Fixtures::user($this->co, 'HR');
        $this->admin = Fixtures::user($this->co, 'ADMIN');
        $this->sa = Fixtures::user($this->co, 'SUPER_ADMIN');
        $this->ess = Fixtures::user($this->co, 'EMPLOYEE', $this->emp);
    }

    private function h(User $u): array
    {
        return $this->authHeaders($u);
    }

    private function mkRun(string $status, int $year = 2026, int $month = 6, ?Company $co = null, ?Employee $emp = null, array $ded = []): PayrollRun
    {
        $co ??= $this->co;
        $run = PayrollRun::create(['company_id' => $co->id, 'year' => $year, 'month' => $month, 'status' => $status]);
        PayrollLine::create([
            'payroll_run_id' => $run->id, 'company_id' => $co->id, 'employee_id' => ($emp ?? $this->emp)->id,
            'earnings_json' => [], 'deductions_json' => $ded,
            'gross_earnings' => '50000.50', 'total_deductions' => '1800', 'net_pay' => '48200.50', 'lop_days' => 1.5,
        ]);

        return $run;
    }

    // ---- access ----

    public function test_reports_require_auth_and_role(): void
    {
        $this->getJson('/api/v1/reports/employee')->assertStatus(401);
        foreach (['attendance', 'leave', 'payroll', 'employee', 'department', 'cost', 'compliance', 'audit'] as $k) {
            $this->getJson("/api/v1/reports/{$k}", $this->h($this->ess))->assertStatus(403)->assertJsonPath('message', 'Forbidden resource');
        }
        $this->getJson('/api/v1/balance-sheets/leave', $this->h($this->ess))->assertStatus(403);
        $this->getJson('/api/v1/reports/employee/export/csv', $this->h($this->ess))->assertStatus(403);
        // audit + email are HR/SUPER_ADMIN only (not ADMIN)
        $this->getJson('/api/v1/reports/audit', $this->h($this->admin))->assertStatus(403);
        $this->postJson('/api/v1/reports/employee/export/email', [], $this->h($this->admin))->assertStatus(403);
        $this->getJson('/api/v1/reports/employee', $this->h($this->admin))->assertOk();
    }

    // ---- JSON reports ----

    public function test_attendance_report_filters_month_and_company(): void
    {
        AttendanceRecord::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'date' => '2026-06-10', 'status' => 'P', 'late_minutes' => 7]);
        AttendanceRecord::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'date' => '2026-07-01', 'status' => 'A']);
        $other = Fixtures::company();
        $oe = Fixtures::employee($other);
        AttendanceRecord::create(['company_id' => $other->id, 'employee_id' => $oe->id, 'date' => '2026-06-11', 'status' => 'P']);

        $res = $this->getJson('/api/v1/reports/attendance?year=2026&month=6', $this->h($this->hr))->assertOk();
        $res->assertJson(['year' => 2026, 'month' => 6]);
        $this->assertSame([[
            'date' => '2026-06-10', 'employeeCode' => 'R001', 'name' => 'Asha Rao', 'department' => 'Eng', 'status' => 'P', 'lateMinutes' => 7,
        ]], $res->json('rows'));
    }

    public function test_leave_report_envelope_has_year_and_rows(): void
    {
        $lt = LeaveType::create(['company_id' => $this->co->id, 'code' => 'CL', 'name' => 'Casual']);
        LeaveApplication::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'leave_type_id' => $lt->id,
            'from_date' => '2026-03-02', 'to_date' => '2026-03-03', 'days' => 2, 'status' => 'PENDING']);
        LeaveApplication::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'leave_type_id' => $lt->id,
            'from_date' => '2025-03-02', 'to_date' => '2025-03-03', 'days' => 2, 'status' => 'PENDING']);

        $res = $this->getJson('/api/v1/reports/leave?year=2026', $this->h($this->sa))->assertOk();
        $this->assertSame(2026, $res->json('year'));
        $this->assertSame([[
            'employeeCode' => 'R001', 'name' => 'Asha Rao', 'department' => 'Eng', 'leaveType' => 'CL',
            'from' => '2026-03-02', 'to' => '2026-03-03', 'days' => 2, 'status' => 'PENDING',
        ]], $res->json('rows'));
    }

    public function test_payroll_report_only_locked_approved_review_runs(): void
    {
        $this->mkRun('LOCKED', 2026, 6);
        $this->mkRun('DRAFT', 2026, 7);
        $res = $this->getJson('/api/v1/reports/payroll', $this->h($this->hr))->assertOk();
        $this->assertSame(['rows'], array_keys($res->json()));
        $rows = $res->json('rows');
        $this->assertCount(1, $rows);
        $this->assertSame(
            ['year' => 2026, 'month' => 6, 'status' => 'LOCKED', 'employeeCode' => 'R001', 'name' => 'Asha Rao', 'department' => 'Eng',
                'gross' => 50000.5, 'deductions' => 1800, 'net' => 48200.5, 'lopDays' => 1.5],
            $rows[0],
        );
        $this->getJson('/api/v1/reports/payroll?month=7', $this->h($this->hr))->assertOk()->assertJsonCount(0, 'rows');
    }

    public function test_employee_and_department_reports(): void
    {
        $mgr = Fixtures::employee($this->co, ['employee_code' => 'R000', 'first_name' => 'Boss']);
        $this->emp->update(['reporting_to_id' => $mgr->id]);
        Fixtures::employee($this->co, ['employee_code' => 'R002', 'department' => 'Eng', 'status' => 'PROBATION']);

        $rows = $this->getJson('/api/v1/reports/employee', $this->h($this->hr))->assertOk()->json('rows');
        $this->assertSame(['R000', 'R001', 'R002'], array_column($rows, 'employeeCode'));
        $this->assertSame('R000 Boss', $rows[1]['manager']);
        $this->assertSame('asha@example.test', $rows[1]['email']);
        $this->assertSame('2026-01-01', $rows[1]['joinedAt']);
        $this->assertTrue($rows[1]['isActive']);

        $dep = collect($this->getJson('/api/v1/reports/department', $this->h($this->hr))->json('rows'))->keyBy('department');
        $this->assertSame(['department' => 'Eng', 'headcount' => 2, 'onProbation' => 1], $dep['Eng']);
        $this->assertSame(1, $dep['Unassigned']['headcount']);
    }

    public function test_cost_report_sums_earning_lines_per_department(): void
    {
        $earn = SalaryComponent::create(['company_id' => $this->co->id, 'code' => 'BASIC', 'name' => 'Basic', 'type' => 'EARNING']);
        $earn2 = SalaryComponent::create(['company_id' => $this->co->id, 'code' => 'HRA', 'name' => 'HRA', 'type' => 'EARNING']);
        $ded = SalaryComponent::create(['company_id' => $this->co->id, 'code' => 'PF', 'name' => 'PF', 'type' => 'DEDUCTION']);
        $s = EmployeeSalaryStructure::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id,
            'effective_from' => '2026-01-01', 'ctc_annual' => '600000', 'is_active' => true]);
        EmployeeSalaryLine::create(['structure_id' => $s->id, 'component_id' => $earn->id, 'amount' => '30000.10']);
        EmployeeSalaryLine::create(['structure_id' => $s->id, 'component_id' => $earn2->id, 'amount' => '20000.20']);
        EmployeeSalaryLine::create(['structure_id' => $s->id, 'component_id' => $ded->id, 'amount' => '1800']);

        $res = $this->getJson('/api/v1/reports/cost', $this->h($this->hr))->assertOk();
        $this->assertSame([[
            'employeeCode' => 'R001', 'name' => 'Asha Rao', 'department' => 'Eng', 'ctcAnnual' => 600000, 'monthlyEarnings' => 50000.3,
        ]], $res->json('rows'));
        $this->assertSame(['Eng' => 50000.3], $res->json('departmentMonthlyCost'));

        // empty company: departmentMonthlyCost must still be a JSON object, not []
        $emptyHr = Fixtures::user(Fixtures::company(), 'HR');
        $raw = $this->getJson('/api/v1/reports/cost', $this->h($emptyHr))->assertOk()->getContent();
        $this->assertStringContainsString('"departmentMonthlyCost":{}', $raw);
    }

    public function test_compliance_report_envelopes(): void
    {
        $none = $this->getJson('/api/v1/reports/compliance?year=2026&month=2', $this->h($this->hr))->assertOk();
        $this->assertSame(['year' => 2026, 'month' => 2, 'rows' => [], 'note' => 'No payroll run for period'], $none->json());

        $this->mkRun('LOCKED', 2026, 6, null, null, [['code' => 'PF', 'amount' => 1800], ['code' => 'PT', 'amount' => 200]]);
        $res = $this->getJson('/api/v1/reports/compliance?year=2026&month=6', $this->h($this->hr))->assertOk();
        $this->assertSame(['year' => 2026, 'month' => 6, 'status' => 'LOCKED'], array_intersect_key($res->json(), array_flip(['year', 'month', 'status'])));
        $this->assertSame([[
            'employeeCode' => 'R001', 'name' => 'Asha Rao', 'gross' => 50000.5, 'pf' => 1800, 'professionalTax' => 200, 'net' => 48200.5,
        ]], $res->json('rows'));
    }

    public function test_audit_report_limit_and_company_scope(): void
    {
        $mk = fn (Company $c, string $action, string $created) => DB::table('audit_logs')->insert([
            'id' => Cuid::generate(), 'company_id' => $c->id, 'action' => $action, 'entity_type' => 'Employee', 'created_at' => $created,
        ]);
        $mk($this->co, 'CREATE', '2026-01-01 10:00:00');
        $mk($this->co, 'UPDATE', '2026-01-02 10:00:00');
        $mk(Fixtures::company(), 'DELETE', '2026-01-03 10:00:00');

        $res = $this->getJson('/api/v1/reports/audit', $this->h($this->hr))->assertOk();
        $this->assertSame(['UPDATE', 'CREATE'], array_column($res->json('rows'), 'action'));
        $this->assertSame('2026-01-02T10:00:00.000Z', $res->json('rows.0.at'));
        $this->assertSame('', $res->json('rows.0.actorId'));
        $this->getJson('/api/v1/reports/audit?limit=1', $this->h($this->sa))->assertJsonCount(1, 'rows');
    }

    // ---- balance sheets ----

    public function test_balance_sheets(): void
    {
        $lt = LeaveType::create(['company_id' => $this->co->id, 'code' => 'CL', 'name' => 'Casual']);
        LeaveBalance::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'leave_type_id' => $lt->id,
            'year' => 2026, 'opening' => 2, 'accrued' => 10, 'used' => 3, 'encashed' => 1, 'carried_forward' => 1, 'adjusted' => 0.5]);
        $res = $this->getJson('/api/v1/balance-sheets/leave?year=2026', $this->h($this->hr))->assertOk();
        $this->assertSame('Leave balance 2026', $res->json('title'));
        $this->assertSame(9.5, $res->json('rows.0.available'));
        $this->assertSame('CL', $res->json('rows.0.leaveType'));

        DB::table('esd_ledger')->insert(['id' => Cuid::generate(), 'company_id' => $this->co->id, 'employee_id' => $this->emp->id,
            'entry_type' => 'DEPOSIT', 'amount' => 500, 'balance_after' => 500, 'year' => 2026, 'created_at' => '2026-02-01 00:00:00']);
        DB::table('esd_ledger')->insert(['id' => Cuid::generate(), 'company_id' => $this->co->id, 'employee_id' => $this->emp->id,
            'entry_type' => 'DEPOSIT', 'amount' => 250.25, 'balance_after' => 750.25, 'year' => 2026, 'created_at' => '2026-03-01 00:00:00']);
        $dep = $this->getJson('/api/v1/balance-sheets/DEPOSIT', $this->h($this->admin))->assertOk();
        $this->assertSame('ESD deposit balance', $dep->json('title'));
        $this->assertSame(750.25, $dep->json('rows.0.balance'));
        $this->assertSame(['title', 'rows'], array_keys($dep->json()));

        DB::table('loan_advances')->insert(['id' => Cuid::generate(), 'company_id' => $this->co->id, 'employee_id' => $this->emp->id,
            'type' => 'LOAN', 'amount' => 12000, 'tenure_months' => 12, 'emi_amount' => 1000, 'outstanding' => 9000, 'status' => 'ACTIVE', 'updated_at' => '2026-01-01 00:00:00']);
        DB::table('loan_advances')->insert(['id' => Cuid::generate(), 'company_id' => $this->co->id, 'employee_id' => $this->emp->id,
            'type' => 'ADVANCE', 'amount' => 3000, 'tenure_months' => 3, 'emi_amount' => 1000, 'outstanding' => 3000, 'status' => 'ACTIVE', 'updated_at' => '2026-01-01 00:00:00']);
        $loan = $this->getJson('/api/v1/balance-sheets/loan', $this->h($this->hr))->json('rows');
        $this->assertCount(1, $loan);
        $this->assertSame(['LOAN', 12000, 9000, 1000], [$loan[0]['type'], $loan[0]['amount'], $loan[0]['outstanding'], $loan[0]['emiAmount']]);

        AttendanceRecord::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'date' => '2026-06-10', 'status' => 'OD']);
        AttendanceRecord::create(['company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'date' => '2026-06-11', 'status' => 'P']);
        $ot = $this->getJson('/api/v1/balance-sheets/overtime?year=2026&month=6', $this->h($this->hr))->json('rows');
        $this->assertCount(1, $ot);

        $this->getJson('/api/v1/balance-sheets/nope', $this->h($this->hr))->assertStatus(404)->assertJsonPath('message', 'Unknown balance sheet: nope');
    }

    // ---- exports ----

    public function test_csv_export(): void
    {
        Fixtures::employee($this->co, ['employee_code' => 'R002', 'first_name' => '=SUM(A1)', 'last_name' => 'Doe, "J"']);
        $res = $this->get('/api/v1/reports/employee/export/csv', $this->h($this->hr))->assertOk();
        $this->assertSame('text/csv; charset=utf-8', $res->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="employees.csv"', $res->headers->get('Content-Disposition'));
        $csv = $res->getContent();
        $lines = explode("\n", $csv);
        $this->assertSame('employeeCode,name,email,mobile,department,designation,status,isActive,joinedAt,exitAt,manager', $lines[0]);
        $this->assertStringStartsWith('R001,Asha Rao,asha@example.test,,Eng,,', $lines[1]);
        $this->assertStringContainsString('true,2026-01-01', $lines[1]);
        $this->assertStringContainsString('"\'=SUM(A1) Doe, ""J"""', $csv);
    }

    public function test_excel_export_has_sheet_and_headers(): void
    {
        $this->mkRun('LOCKED', 2026, 6);
        $res = $this->get('/api/v1/reports/payroll/export/excel', $this->h($this->sa))->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $res->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="payroll.xlsx"', $res->headers->get('Content-Disposition'));
        $tmp = tempnam(sys_get_temp_dir(), 't').'.xlsx';
        file_put_contents($tmp, $res->getContent());
        $sheet = IOFactory::load($tmp)->getActiveSheet();
        @unlink($tmp);
        $this->assertSame('Payroll', $sheet->getTitle());
        $this->assertSame(['year', 'month', 'status', 'employeeCode', 'name', 'department', 'gross', 'deductions', 'net', 'lopDays'], array_values($sheet->rangeToArray('A1:J1')[0]));
        $this->assertSame('R001', $sheet->getCell('D2')->getValue());
        $this->assertEquals(50000.5, $sheet->getCell('G2')->getValue());
    }

    public function test_excel_export_for_esd_title_with_slash_does_not_fail(): void
    {
        $res = $this->get('/api/v1/reports/esd/export/excel', $this->h($this->hr))->assertOk();
        $this->assertSame('attachment; filename="esd__deposit.xlsx"', $res->headers->get('Content-Disposition'));
    }

    public function test_pdf_export_is_escaped_html(): void
    {
        Fixtures::employee($this->co, ['employee_code' => 'R002', 'first_name' => '<script>x</script>']);
        $res = $this->get('/api/v1/reports/employee/export/pdf', $this->h($this->admin))->assertOk();
        $this->assertSame('text/html; charset=utf-8', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('<h1>Employees</h1>', $res->getContent());
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $res->getContent());
        $this->assertStringNotContainsString('Content-Disposition', (string) $res->headers->get('Content-Disposition'));
    }

    public function test_unknown_kind_is_404_for_every_export(): void
    {
        $this->getJson('/api/v1/reports/bogus/export/csv', $this->h($this->hr))->assertStatus(404)->assertJsonPath('message', 'Unknown report: bogus');
        $this->getJson('/api/v1/reports/bogus/export/excel', $this->h($this->hr))->assertStatus(404);
        $this->getJson('/api/v1/balance-sheets/bogus/export/pdf', $this->h($this->hr))->assertStatus(404)->assertJsonPath('message', 'Unknown balance sheet: bogus');
        $this->postJson('/api/v1/reports/bogus/export/email', [], $this->h($this->hr))->assertStatus(404);
        // report kind is case sensitive (balance kinds are lowercased)
        $this->getJson('/api/v1/reports/Employee/export/csv', $this->h($this->hr))->assertStatus(404);
    }

    public function test_balance_sheet_exports(): void
    {
        $this->get('/api/v1/balance-sheets/deposit/export/csv', $this->h($this->hr))->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="esd_deposit_balance.csv"');
        $this->get('/api/v1/balance-sheets/fnf/export/excel', $this->h($this->hr))->assertOk();
        $this->get('/api/v1/balance-sheets/salary/export/pdf', $this->h($this->hr))->assertOk();
    }

    // ---- email ----

    public function test_email_not_configured_is_503(): void
    {
        $this->app->instance(ReportMailer::class, new class extends ReportMailer
        {
            public function isConfigured(): bool
            {
                return false;
            }
        });
        $this->postJson('/api/v1/reports/employee/export/email', [], $this->h($this->hr))->assertStatus(503);
    }

    public function test_email_without_account_address_is_400(): void
    {
        $this->app->instance(ReportMailer::class, new class extends ReportMailer
        {
            public function isConfigured(): bool
            {
                return true;
            }
        });
        $noMail = Fixtures::user($this->co, 'HR', null, ['email' => null]);
        $this->postJson('/api/v1/reports/employee/export/email', [], $this->h($noMail))->assertStatus(400);
    }

    public function test_email_sends_csv_to_own_address_and_logs(): void
    {
        $sent = new \ArrayObject;
        $this->app->instance(ReportMailer::class, new class($sent) extends ReportMailer
        {
            public function __construct(private \ArrayObject $sent) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function sendCsv(string $to, string $subject, string $text, string $filename, string $csv): array
            {
                $this->sent[] = compact('to', 'subject', 'filename', 'csv');

                return ['ok' => true, 'attempts' => 1, 'error' => null];
            }
        });

        $res = $this->postJson('/api/v1/reports/employee/export/email', [], $this->h($this->hr))->assertStatus(201);
        $masked = substr((string) $this->hr->email, 0, 1).'***@example.test';
        $this->assertSame(['ok' => true, 'rows' => 1, 'channel' => 'EMAIL', 'sentTo' => $masked], $res->json());
        $this->assertSame($this->hr->email, $sent[0]['to']);
        $this->assertSame('Employees.csv', $sent[0]['filename']);
        $this->assertStringStartsWith("\u{FEFF}employeeCode,", $sent[0]['csv']);
        $this->assertSame(1, DB::table('notification_dispatch_logs')->where('company_id', $this->co->id)->where('status', 'SENT')->count());
        $this->assertSame(1, DB::table('notifications')->where('company_id', $this->co->id)->where('user_id', $this->hr->id)->count());
    }

    public function test_export_engine_helpers(): void
    {
        $this->assertSame('esd__deposit', ExportEngine::slug('ESD / Deposit'));
        $this->assertSame('exit__ff', ExportEngine::slug('Exit & F&F'));
        $this->assertSame('', ExportEngine::rowsToCsv([]));
        $this->assertSame("a,b\n1.5,true\n,x", ExportEngine::rowsToCsv([['a' => 1.5, 'b' => true], ['a' => null, 'b' => 'x']]));
    }
}
