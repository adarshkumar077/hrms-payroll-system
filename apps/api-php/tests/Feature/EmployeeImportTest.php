<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Services\EmployeeImport\EmployeeImportParser as P;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\Fixtures;
use Tests\TestCase;

/** Ports employee-import.parser.spec.ts and employee-import.integration.spec.ts. */
class EmployeeImportTest extends TestCase
{
    use DatabaseTransactions;

    private const HEAD = ['Employee ID', 'Full Name', 'Mobile Number', 'Email', 'Joining Date', 'Department', 'Designation', 'Gross Monthly Salary'];

    private function xlsx(array $rows): string
    {
        $wb = new Spreadsheet;
        $wb->getActiveSheet()->setTitle('Employees')->fromArray($rows, null, 'A1', true);
        $tmp = tempnam(sys_get_temp_dir(), 'x');
        (new Xlsx($wb))->save($tmp);
        $b = (string) file_get_contents($tmp);
        unlink($tmp);

        return $b;
    }

    private function upload(string $bytes, string $name = 'employees.xlsx'): UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'u');
        file_put_contents($tmp, $bytes);

        return new UploadedFile($tmp, $name, null, null, true);
    }

    // ---- parser (pure) ----

    public function test_reads_xlsx_and_normalises_values(): void
    {
        $p = P::parseFile('staff.xlsx', $this->xlsx([self::HEAD, ['T001', 'Test Person', '9876543210', 'Test.Person@Example.com', '01-04-2026', 'IT', 'Engineer', '45,000']]));
        $this->assertSame([], $p['missingColumns']);
        $r = P::validateRow($p['rows'][0]['rowNumber'], $p['rows'][0]['values']);
        $this->assertSame('ready', $r['status'], json_encode($r['errors']));
        $this->assertSame([
            'employeeCode' => 'T001', 'firstName' => 'Test', 'lastName' => 'Person', 'mobile' => '9876543210', 'email' => 'test.person@example.com',
            'joiningDate' => '2026-04-01', 'department' => 'IT', 'designation' => 'Engineer', 'grossMonthly' => 45000.0, 'dateOfBirth' => null, 'gender' => null,
        ], $r['data']);
    }

    public function test_accepts_aliases_and_excel_cells(): void
    {
        $p = P::parseFile('s.xlsx', $this->xlsx([
            ['Emp Code', 'Name', 'Phone', 'Email ID', 'DOJ', 'Dept', 'Position', 'Salary'],
            ['T002', 'A B', 9876543211, 'a@b.co', 45672, 'HR', 'Exec', 30000], // 45672 = 2025-01-15
        ]));
        $r = P::validateRow(2, $p['rows'][0]['values']);
        $this->assertSame('ready', $r['status'], json_encode($r['errors']));
        $this->assertSame('2025-01-15', $r['data']['joiningDate']);
        $this->assertSame('9876543211', $r['data']['mobile']);
    }

    public function test_reports_missing_columns(): void
    {
        $p = P::parseFile('s.xlsx', $this->xlsx([['Employee ID', 'Full Name'], ['T1', 'X']]));
        $this->assertSame(['Mobile Number', 'Email', 'Joining Date', 'Department', 'Designation', 'Gross Monthly Salary'], $p['missingColumns']);
    }

    public function test_reads_csv_with_quotes_and_bom(): void
    {
        $csv = "\xEF\xBB\xBF".implode(',', self::HEAD)."\nT003,\"Doe, Jane\",+91 98765 43212,jane@x.in,2026-02-01,Finance,\"Sr, Accountant\",52000\n";
        $p = P::parseFile('s.csv', $csv);
        $r = P::validateRow(2, $p['rows'][0]['values']);
        $this->assertSame('ready', $r['status'], json_encode($r['errors']));
        $this->assertSame('Sr, Accountant', $r['data']['designation']);
        $this->assertSame('9876543212', $r['data']['mobile']);
    }

    public function test_rejects_non_spreadsheets(): void
    {
        foreach ([['evil.xlsx', 'not a zip'], ['evil.exe', 'MZ']] as [$n, $c]) {
            try {
                P::parseFile($n, $c);
                $this->fail('expected exception');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('.xlsx', $e->getMessage());
            }
        }
    }

    public function test_flags_each_invalid_field(): void
    {
        $r = P::validateRow(5, [
            'employeeCode' => '', 'fullName' => '=HYPERLINK("x")', 'mobile' => '12345', 'email' => 'nope', 'joiningDate' => '31-02-2026',
            'department' => '', 'designation' => 'D', 'grossMonthly' => '-5',
        ]);
        $this->assertSame('error', $r['status']);
        $fields = array_column($r['errors'], 'field');
        sort($fields);
        $this->assertSame(['Department', 'Email', 'Employee ID', 'Full Name', 'Gross Monthly Salary', 'Joining Date', 'Mobile Number'], $fields);
    }

    public function test_helpers(): void
    {
        $this->assertSame('9876543210', P::normalizeMobile('+91-98765-43210'));
        $this->assertSame('9876543210', P::normalizeMobile('09876543210'));
        $this->assertNull(P::normalizeMobile('5876543210'));
        $this->assertSame('2026-04-01', P::parseDate('2026-04-01'));
        $this->assertSame('2026-04-01', P::parseDate('01/04/2026'));
        $this->assertSame('2026-04-01', P::parseDate(46113));
        $this->assertNull(P::parseDate('2026-13-01'));
    }

    public function test_template_has_documented_headers_and_no_data(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 't');
        file_put_contents($tmp, P::buildTemplate());
        $ws = IOFactory::createReader('Xlsx')->load($tmp)->getSheetByName('Employees');
        unlink($tmp);
        $this->assertSame(P::TEMPLATE_HEADERS, array_values(array_filter($ws->toArray()[0])));
        $this->assertSame(1, $ws->getHighestRow());
    }

    // ---- endpoints ----

    private function ctx(): array
    {
        $co = Fixtures::company();
        Fixtures::role($co, 'EMPLOYEE');
        Employee::create(['company_id' => $co->id, 'employee_code' => 'IMP-EXIST', 'first_name' => 'Existing', 'mobile' => '9811111111', 'email' => 'existing@imp.test']);

        return [$co, Fixtures::user($co, 'SUPER_ADMIN'), Fixtures::user($co, 'HR'), Fixtures::user($co, 'ADMIN'), Fixtures::user($co, 'EMPLOYEE', Fixtures::employee($co))];
    }

    public function test_template_download_and_jobs_roles(): void
    {
        [$co, $sa, $hr, $admin, $emp] = $this->ctx();
        $r = $this->get('/api/v1/employee-import/template', $this->authHeaders($hr))->assertOk();
        $this->assertSame('attachment; filename="eitf-employee-import-template.xlsx"', $r->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('PK', $r->getContent());
        $this->get('/api/v1/employee-import/template', $this->authHeaders($emp))->assertStatus(403);
        $this->getJson('/api/v1/employee-import/jobs', $this->authHeaders($emp))->assertStatus(403);
        $this->getJson('/api/v1/employee-import/jobs', $this->authHeaders($admin))->assertOk()->assertJsonCount(0);
    }

    public function test_preview_reports_errors_duplicates_and_clashes(): void
    {
        [$co, $sa, $hr, $admin, $emp] = $this->ctx();
        $bytes = $this->xlsx([
            self::HEAD,
            ['IMP-001', 'Asha Test', '9822222221', 'asha@imp.test', '01-04-2026', 'IT', 'Engineer', 40000],
            ['IMP-002', 'Bad Mobile', '12345', 'bad@imp.test', '01-04-2026', 'IT', 'Engineer', 40000],
            ['IMP-003', 'Dup Email', '9822222223', 'asha@imp.test', '01-04-2026', 'IT', 'Engineer', 40000],
            ['IMP-EXIST', 'Existing', '9811111112', 'existing2@imp.test', '01-04-2026', 'IT', 'Engineer', 40000],
            ['IMP-004', 'Clash Mobile', '9811111111', 'clash@imp.test', '01-04-2026', 'IT', 'Engineer', 40000],
        ]);
        $r = $this->post('/api/v1/employee-import/preview', ['file' => $this->upload($bytes)], $this->authHeaders($hr) + ['Accept' => 'application/json'])->assertStatus(201);
        $this->assertSame(['totalRows' => 5, 'ready' => 1, 'existing' => 1, 'errors' => 3], $r->json('summary'));
        $r->assertJsonPath('canImport', false);
        $by = array_column($r->json('rows'), null, 'employeeCode');
        $this->assertSame('Mobile Number', $by['IMP-002']['errors'][0]['field']);
        $this->assertStringContainsString('duplicate of row 2', json_encode($by['IMP-003']['errors']));
        $this->assertStringContainsString('already registered to employee IMP-EXIST', json_encode($by['IMP-004']['errors']));
        $this->assertSame('exists', $by['IMP-EXIST']['status']);
        $this->assertSame(1, Employee::where('company_id', $co->id)->whereNotNull('mobile')->where('employee_code', 'like', 'IMP%')->count());
        $job = \App\Models\ImportJob::find($r->json('jobId'));
        $this->assertStringNotContainsString('@imp.test', json_encode($job->errorReport));
        $this->assertStringNotContainsString('9822222223', json_encode($job->errorReport));
        $this->getJson('/api/v1/employee-import/jobs', $this->authHeaders($hr))->assertOk()->assertJsonCount(1)->assertJsonPath('0.status', 'PREVIEWED');
    }

    public function test_preview_input_validation_and_roles(): void
    {
        [$co, $sa, $hr, $admin, $emp] = $this->ctx();
        $h = $this->authHeaders($hr);
        $this->postJson('/api/v1/employee-import/preview', [], $h)->assertStatus(400)->assertJsonPath('message', 'Choose the employee Excel (.xlsx) or .csv file.');
        $this->post('/api/v1/employee-import/preview', ['file' => $this->upload('junk')], $h)->assertStatus(400)->assertJsonPath('message', 'Upload an .xlsx (Excel) or .csv file.');
        $this->post('/api/v1/employee-import/preview', ['file' => $this->upload($this->xlsx([['Employee ID', 'Full Name'], ['A', 'B']]))], $h)->assertStatus(400)
            ->assertJsonPath('message', 'Missing required column(s): Mobile Number, Email, Joining Date, Department, Designation, Gross Monthly Salary. Download the template for the expected headers.');
        $this->post('/api/v1/employee-import/preview', ['file' => $this->upload('x')], $this->authHeaders($emp))->assertStatus(403);
    }

    public function test_commit_flow_and_safe_reimport(): void
    {
        [$co, $sa, $hr, $admin, $emp] = $this->ctx();
        $good = $this->xlsx([
            self::HEAD,
            ['IMP-101', 'Ravi Test', '9833333331', 'ravi@imp.test', '2026-04-01', 'Finance', 'Accountant', 52000],
            ['IMP-102', 'Meera Test', '+91 98333 33332', 'Meera@Imp.Test', '15/05/2026', 'HR', 'Executive', 35000],
            ['IMP-EXIST', 'Existing', '9811111111', 'existing@imp.test', '01-04-2026', 'IT', 'Engineer', 40000],
        ]);
        $sah = $this->authHeaders($sa);
        $p = $this->post('/api/v1/employee-import/preview', ['file' => $this->upload($good)], $sah + ['Accept' => 'application/json'])->assertStatus(201);
        $p->assertJsonPath('canImport', true);
        $this->assertSame(['totalRows' => 3, 'ready' => 2, 'existing' => 1, 'errors' => 0], $p->json('summary'));
        $jobId = $p->json('jobId');
        $h = $sah + ['Accept' => 'application/json'];

        $this->post('/api/v1/employee-import/commit', ['file' => $this->upload($good), 'jobId' => $jobId, 'backupConfirmed' => 'true'], $this->authHeaders($hr))->assertStatus(403);
        $this->post('/api/v1/employee-import/commit', ['file' => $this->upload($good), 'jobId' => $jobId, 'backupConfirmed' => 'false'], $h)->assertStatus(400)
            ->assertJsonPath('message', 'Confirm that a verified database backup was taken before importing.');
        $other = $this->xlsx([self::HEAD, ['IMP-999', 'Other', '9844444444', 'o@imp.test', '2026-04-01', 'X', 'Y', 1000]]);
        $this->post('/api/v1/employee-import/commit', ['file' => $this->upload($other), 'jobId' => $jobId, 'backupConfirmed' => 'true'], $h)->assertStatus(400)
            ->assertJsonPath('message', 'The file differs from the previewed file. Preview this file first.');
        $this->post('/api/v1/employee-import/commit', ['file' => $this->upload($good), 'jobId' => 'nope', 'backupConfirmed' => 'true'], $h)->assertStatus(404);

        $r = $this->post('/api/v1/employee-import/commit', ['file' => $this->upload($good), 'jobId' => $jobId, 'backupConfirmed' => 'true'], $h)->assertStatus(201);
        $this->assertSame(['COMPLETED', 2, 1, []], [$r->json('status'), $r->json('created'), $r->json('skippedExisting'), $r->json('failed')]);

        $meera = Employee::where('company_id', $co->id)->where('employee_code', 'IMP-102')->with('user')->first();
        $this->assertSame('meera@imp.test', $meera->email);
        $this->assertSame('9833333332', $meera->mobile);
        $this->assertSame('HR', $meera->department);
        $this->assertTrue($meera->user->force_password_change);
        $this->assertSame(35000.0, \App\Models\EmployeePayrollConfig::where('employee_id', $meera->id)->first()->gross_monthly->toFloat());
        $this->assertSame('Existing', Employee::where('company_id', $co->id)->where('employee_code', 'IMP-EXIST')->first()->first_name);
        $this->assertDatabaseHas('import_jobs', ['id' => $jobId, 'status' => 'COMPLETED', 'success_rows' => 2]);

        // a preview can be used only once
        $this->post('/api/v1/employee-import/commit', ['file' => $this->upload($good), 'jobId' => $jobId, 'backupConfirmed' => 'true'], $h)->assertStatus(400)
            ->assertJsonPath('message', 'This preview was already used. Preview the file again.');

        // re-importing the same file creates nothing
        $before = Employee::where('company_id', $co->id)->count();
        $again = $this->xlsx([
            self::HEAD,
            ['IMP-101', 'Ravi Test', '9833333331', 'ravi@imp.test', '2026-04-01', 'Finance', 'Accountant', 52000],
            ['IMP-102', 'Meera Test', '+91 98333 33332', 'meera@imp.test', '15/05/2026', 'HR', 'Executive', 35000],
        ]);
        $p2 = $this->post('/api/v1/employee-import/preview', ['file' => $this->upload($again)], $h)->assertStatus(201);
        $this->assertSame(['totalRows' => 2, 'ready' => 0, 'existing' => 2, 'errors' => 0], $p2->json('summary'));
        $p2->assertJsonPath('canImport', false);
        $this->assertSame($before, Employee::where('company_id', $co->id)->count());
    }
}
