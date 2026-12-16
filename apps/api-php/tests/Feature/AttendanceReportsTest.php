<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeePayrollConfig;
use App\Models\User;
use App\Services\Ledger\MonthLedger;
use App\Services\Payroll\PayrollService;
use App\Support\AuthUser;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\Support\Fixtures;
use Tests\TestCase;

/**
 * Monthly workbook, sheet JSON, SA dashboard and attendance reports — every number must equal the
 * MonthLedger (and the payroll run once generated). March 2027: 31 days, weekly offs 7/14/21/27/28.
 */
class AttendanceReportsTest extends TestCase
{
    use DatabaseTransactions;

    private const WEEKLY_OFFS = ['2027-03-07', '2027-03-14', '2027-03-21', '2027-03-27', '2027-03-28'];

    private Company $co;

    private User $hr;

    private Employee $e1;

    private Employee $e2;

    private Employee $e3;

    protected function setUp(): void
    {
        parent::setUp();
        MonthLedger::$todayOverride = '2027-12-31';
        $this->co = Fixtures::company(['name' => 'Acme Pvt Ltd']);
        Settings::put($this->co->id, 'incentive.amount', 500);
        $this->hr = Fixtures::user($this->co, 'SUPER_ADMIN');

        // E1: late ×3 (3rd → half day), one absent, PF fixed, ESD, a custom allowance and deduction.
        $this->e1 = $this->emp(31000, [
            'pf' => ['enabled' => true, 'mode' => 'fixed', 'value' => 3600],
            'esd' => ['enabled' => true, 'amount' => 500, 'type' => 'monthly'],
            'custom' => [['name' => 'Canteen', 'amount' => 200]],
        ], [['name' => 'Phone', 'amount' => 300]], ['employee_code' => 'R001', 'first_name' => 'Asha', 'department' => 'Ops', 'designation' => 'Lead']);
        foreach (['2027-03-02', '2027-03-03', '2027-03-04'] as $d) {
            $this->rec($this->e1, $d, 'L', ['is_late' => true, 'late_minutes' => 25, 'check_in_at' => "{$d} 05:10:00",
                'check_out_at' => "{$d} 13:30:00", 'work_minutes' => 500, 'overtime_minutes' => 0]);
        }
        $this->rec($this->e1, '2027-03-05', 'P', ['check_in_at' => '2027-03-05 04:30:00', 'check_out_at' => '2027-03-05 15:30:00',
            'work_minutes' => 660, 'overtime_minutes' => 90]);
        $this->presentAll($this->e1, ['2027-03-02', '2027-03-03', '2027-03-04', '2027-03-05', '2027-03-10']);

        // E2: full month, PF statutory → fixed 3,600, incentive eligible.
        $this->e2 = $this->emp(25000, ['pf' => ['enabled' => true, 'mode' => 'statutory']], [], ['employee_code' => 'R002', 'first_name' => 'Bala']);
        $this->presentAll($this->e2);

        // E3: no salary configured.
        $this->e3 = $this->emp(null, [], [], ['employee_code' => 'R003', 'first_name' => 'Chitra']);
        $this->presentAll($this->e3);
    }

    protected function tearDown(): void
    {
        MonthLedger::$todayOverride = null;
        gc_collect_cycles();
        parent::tearDown();
    }

    private function emp(int|float|null $gross, array $deductions = [], array $customAllowances = [], array $attrs = []): Employee
    {
        $e = Fixtures::employee($this->co, $attrs);
        if ($gross !== null) {
            EmployeePayrollConfig::create([
                'company_id' => $this->co->id, 'employee_id' => $e->id, 'gross_monthly' => $gross, 'effective_from' => '2027-01-01',
                'config_json' => ['allowances' => ['custom' => $customAllowances], 'deductions' => $deductions + [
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

    private function presentAll(Employee $e, array $except = []): void
    {
        for ($d = 1; $d <= 31; $d++) {
            $k = sprintf('2027-03-%02d', $d);
            if (! in_array($k, self::WEEKLY_OFFS, true) && ! in_array($k, $except, true)) {
                $this->rec($e, $k, 'P');
            }
        }
    }

    private function h(): array
    {
        return $this->authHeaders($this->hr, ['SUPER_ADMIN']);
    }

    private function ledgers(): array
    {
        return collect(app(MonthLedger::class)->forCompany($this->co->id, 2027, 3))->keyBy(fn ($l) => $l['employee']['code'])->all();
    }

    private function load(string $bytes): Spreadsheet
    {
        $f = tempnam(sys_get_temp_dir(), 'xt').'.xlsx';
        file_put_contents($f, $bytes);
        $book = IOFactory::load($f);
        @unlink($f);

        return $book;
    }

    /** First row whose column A equals $text. */
    private function findRow(Worksheet $ws, string $text, int $from = 1): ?int
    {
        for ($r = $from; $r <= $ws->getHighestRow(); $r++) {
            if ((string) $ws->getCell("A{$r}")->getValue() === $text) {
                return $r;
            }
        }

        return null;
    }

    private function generate(): void
    {
        $sa = new AuthUser('sa', $this->co->id, null, null, 'SA', ['SUPER_ADMIN'], null, [], false, 'ACTIVE');
        app(PayrollService::class)->generate($sa, 2027, 3);
    }

    public function test_monthly_workbook_net_equals_ledger_and_payroll_run(): void
    {
        $l = $this->ledgers();
        $this->assertTrue($l['R001']['days'][3]['lateConverted']); // 4 Mar = 3rd late → HD
        $this->assertNull($l['R003']['netPayable']);

        $res = $this->get('/api/v1/attendance/sheet/export/excel?year=2027&month=3&scope=all', $this->h())->assertOk();
        $this->assertStringContainsString('filename="attendance-payroll-all-2027-03.xlsx"', $res->headers->get('Content-Disposition'));
        $book = $this->load($res->getContent());
        $this->assertSame(['Payroll Register', 'Summary'], $book->getSheetNames());

        // Register: each employee block's NET PAYABLE formula = ledger net; no-salary block shows "—".
        $reg = $book->getSheetByName('Payroll Register');
        $this->assertSame('Acme Pvt Ltd', $reg->getCell('A1')->getValue());
        $row = 1;
        foreach (['R001', 'R002', 'R003'] as $code) {
            $row = $this->findRow($reg, 'NET PAYABLE', $row + 1);
            $this->assertNotNull($row, "net row for {$code}");
            $cell = $reg->getCell("D{$row}");
            if ($l[$code]['netPayable'] === null) {
                $this->assertSame('—', $cell->getValue());
            } else {
                $this->assertStringStartsWith('=', (string) $cell->getValue());
                $this->assertEqualsWithDelta($l[$code]['netPayable'], $cell->getCalculatedValue(), 0.001, "{$code} register net");
            }
        }
        // The earnings cell is the ROUND formula over gross / paid days / calendar days.
        $earnRow = $this->findRow($reg, 'Monthly earnings');
        $this->assertStringStartsWith('=ROUND(', $reg->getCell("D{$earnRow}")->getValue());
        $this->assertEqualsWithDelta($l['R001']['earnings']['base'], $reg->getCell("D{$earnRow}")->getCalculatedValue(), 0.001);

        // Summary: per-employee net and the TOTAL row.
        $sum = $book->getSheetByName('Summary');
        $expectedTotal = 0;
        foreach (['R001', 'R002', 'R003'] as $code) {
            $r = $this->findRow($sum, $code);
            $net = $sum->getCell("Q{$r}")->getCalculatedValue();
            if ($l[$code]['netPayable'] === null) {
                $this->assertSame('—', $net);
                $this->assertSame('—', $sum->getCell("D{$r}")->getCalculatedValue());
            } else {
                $this->assertEqualsWithDelta($l[$code]['netPayable'], $net, 0.001, "{$code} summary net");
                $this->assertEqualsWithDelta($l[$code]['deductions']['tds'], $sum->getCell("K{$r}")->getCalculatedValue(), 0.001);
                $expectedTotal += $l[$code]['netPayable'];
            }
        }
        $t = $this->findRow($sum, 'TOTAL');
        $this->assertStringStartsWith('=SUM(', $sum->getCell("Q{$t}")->getValue());
        $this->assertEqualsWithDelta($expectedTotal, $sum->getCell("Q{$t}")->getCalculatedValue(), 0.001);
        $this->assertSame('No payroll run generated for this month', $sum->getCell('D'.$this->findRow($sum, 'Payroll run'))->getValue());

        // After generating the run: run net equals the workbook total and the check says YES.
        $this->generate();
        $runTotal = (float) DB::selectOne('select sum(l.net_pay) t from payroll_lines l join payroll_runs r on r.id = l.payroll_run_id where r.company_id = ? and r.year = 2027 and r.month = 3', [$this->co->id])->t;
        $book = $this->load($this->get('/api/v1/attendance/sheet/export/excel?year=2027&month=3&scope=all', $this->h())->assertOk()->getContent());
        $sum = $book->getSheetByName('Summary');
        $t = $this->findRow($sum, 'TOTAL');
        $this->assertEqualsWithDelta($runTotal, $sum->getCell("Q{$t}")->getCalculatedValue(), 0.001, 'Excel total = payroll run net');
        $this->assertEqualsWithDelta($runTotal, $sum->getCell('D'.$this->findRow($sum, 'Payroll run net payable'))->getCalculatedValue(), 0.001);
        $this->assertSame('YES', $sum->getCell('D'.$this->findRow($sum, 'Matches payroll'))->getCalculatedValue());

        // One-employee export keeps its filename.
        $one = $this->get("/api/v1/attendance/sheet/export/excel?year=2027&month=3&scope=one&employeeId={$this->e1->id}", $this->h())->assertOk();
        $this->assertStringContainsString('attendance-payroll-R001-2027-03.xlsx', $one->headers->get('Content-Disposition'));
    }

    public function test_sheet_json_uses_ledger_days(): void
    {
        $l = $this->ledgers();
        $rows = collect($this->getJson('/api/v1/attendance/sheet?year=2027&month=3', $this->h())->assertOk()->json('rows'))->groupBy('employeeCode');
        foreach (['R001', 'R002', 'R003'] as $code) {
            foreach ($rows[$code] as $i => $row) {
                $d = $l[$code]['days'][$i];
                $this->assertSame($d['date'], $row['date']);
                $this->assertSame($d['status'], $row['status']);
                $this->assertEquals($d['earning'], $row['todaysEarnings'], "{$code} {$d['date']}");
                $this->assertSame($d['lateNo'], $row['lateNo']);
                $this->assertSame($d['lateConverted'], $row['lateConverted']);
                $this->assertTrue($row['counted']);
            }
        }
        $this->assertSame('HD', $rows['R001'][3]['status']);
        $this->assertTrue($rows['R001'][3]['lateConverted']);
        $this->assertEquals($l['R001']['earnings']['base'], $rows['R001'][30]['runningTotal']);
        $this->assertNull($rows['R003'][0]['todaysEarnings']);
        $this->assertNull($rows['R003'][0]['runningTotal']);
        $this->assertNull($rows['R003'][0]['dailySalary']);
    }

    public function test_dashboard_today(): void
    {
        MonthLedger::$todayOverride = '2027-03-15';
        AttendanceRecord::where('employee_id', '!=', '')->where('date', '>=', '2027-03-12')->whereIn('employee_id', [$this->e1->id, $this->e2->id, $this->e3->id])->delete();
        $this->rec($this->e1, '2027-03-15', 'L', ['is_late' => true, 'late_minutes' => 12, 'check_in_at' => '2027-03-15 04:57:00',
            'check_in_maps_url' => 'https://maps.google.com/?q=19.1,72.8']);
        $this->rec($this->e3, '2027-03-12', 'P', ['check_in_at' => '2027-03-12 04:30:00']); // past, still open

        $d = $this->getJson('/api/v1/attendance/dashboard/today', $this->h())->assertOk()->json();
        $this->assertSame('2027-03-15', $d['date']);
        $this->assertSame(3, $d['totalEmployees']);
        $this->assertSame(1, $d['present']);
        $this->assertSame(1, $d['late']);
        $this->assertSame(2, $d['notCheckedInYet']);
        $this->assertSame(0, $d['absent']);
        $emp = collect($d['employees'])->keyBy('employeeCode');
        $this->assertSame('L', $emp['R001']['status']);
        $this->assertTrue($emp['R001']['isLate']);
        $this->assertSame('10:27 am', $emp['R001']['inTime']);
        $this->assertSame('https://maps.google.com/?q=19.1,72.8', $emp['R001']['checkInMapsUrl']);
        $this->assertEquals(1000, $emp['R001']['earning']);
        $this->assertNull($emp['R003']['earning']);
        $this->assertSame('NOT_CHECKED_IN', $emp['R002']['status']);
        $this->assertEquals(1000, $d['todaysEarnings']);

        $past = $this->getJson('/api/v1/attendance/dashboard/today?date=2027-03-12', $this->h())->assertOk()->json();
        $this->assertSame(1, $past['missingCheckouts']);
        $this->assertSame(2, $past['absent']);
        $sun = $this->getJson('/api/v1/attendance/dashboard/today?date=2027-03-14', $this->h())->assertOk()->json();
        $this->assertSame(3, $sun['weeklyOff']);
        $this->getJson('/api/v1/attendance/dashboard/today?date=2027-13-01', $this->h())->assertStatus(400);

        $me = Fixtures::user($this->co, 'EMPLOYEE', $this->e1);
        $this->getJson('/api/v1/attendance/dashboard/today', $this->authHeaders($me, ['EMPLOYEE']))->assertForbidden();
    }

    public function test_reports_json_excel_pdf(): void
    {
        $l = $this->ledgers();
        $lt = DB::table('leave_types')->insertGetId(['id' => 'lt'.uniqid(), 'company_id' => $this->co->id, 'code' => 'PL', 'name' => 'Paid Leave',
            'is_paid' => true, 'updated_at' => now()], 'id');
        DB::table('leave_applications')->insert(['id' => 'la'.uniqid(), 'company_id' => $this->co->id, 'employee_id' => $this->e2->id,
            'leave_type_id' => $lt, 'from_date' => '2027-03-29', 'to_date' => '2027-03-29', 'days' => 1, 'status' => 'PENDING', 'updated_at' => now()]);

        $q = "year=2027&month=3";
        $emp = "&employeeId={$this->e1->id}";
        foreach (['daily' => "&date=2027-03-04", 'monthly' => '', 'employee' => $emp, 'present-absent' => '', 'late-marks' => '', 'half-days' => '',
            'leave' => '', 'holidays' => '', 'overtime' => '', 'payroll' => '', 'deductions' => '', 'annual' => '', 'salary-slip' => $emp,
            'complete-payroll' => ''] as $kind => $extra) {
            $json = $this->getJson("/api/v1/reports/attendance/{$kind}?{$q}{$extra}", $this->h())->assertOk()->json();
            $this->assertSame($kind, $json['kind']);
            foreach (['title', 'period', 'columns', 'rows', 'totals', 'notes', 'meta', 'company', 'generatedAt'] as $k) {
                $this->assertArrayHasKey($k, $json, "{$kind}.{$k}");
            }
            $x = $this->get("/api/v1/reports/attendance/{$kind}/export/excel?{$q}{$extra}", $this->h())->assertOk();
            $this->assertStringStartsWith('PK', $x->getContent(), "{$kind} xlsx");
            $p = $this->get("/api/v1/reports/attendance/{$kind}/export/pdf?{$q}{$extra}", $this->h())->assertOk();
            $this->assertSame('application/pdf', $p->headers->get('Content-Type'));
            $this->assertStringStartsWith('%PDF', $p->getContent(), "{$kind} pdf");
        }

        $pay = $this->getJson("/api/v1/reports/attendance/payroll?{$q}", $this->h())->json();
        $rows = collect($pay['rows'])->keyBy('employeeCode');
        $this->assertEquals($l['R001']['netPayable'], $rows['R001']['netPayable']);
        $this->assertNull($rows['R003']['netPayable']);
        $this->assertNull($rows['R003']['pf']);
        $this->assertEqualsWithDelta($l['R001']['netPayable'] + $l['R002']['netPayable'], $pay['totals']['netPayable'], 0.001);
        $this->assertNull($pay['meta']['run']);

        // Excel TOTAL row (SUM formula) equals the JSON total.
        $book = $this->load($this->get("/api/v1/reports/attendance/payroll/export/excel?{$q}", $this->h())->getContent());
        $ws = $book->getActiveSheet();
        $t = $this->findRow($ws, 'TOTAL');
        $netCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(array_search('netPayable', array_column($pay['columns'], 'key')) + 1);
        $this->assertEqualsWithDelta($pay['totals']['netPayable'], $ws->getCell("{$netCol}{$t}")->getCalculatedValue(), 0.001);
        $r3 = $this->findRow($ws, 'R003');
        $this->assertSame('—', $ws->getCell("{$netCol}{$r3}")->getValue());

        $late = $this->getJson("/api/v1/reports/attendance/late-marks?{$q}", $this->h())->json();
        $this->assertSame(3, $late['meta']['count']);
        $this->assertSame(1, $late['meta']['converted']);
        $this->assertSame([1, 2, 3], array_column($late['rows'], 'lateNo'));
        $half = $this->getJson("/api/v1/reports/attendance/half-days?{$q}", $this->h())->json();
        $this->assertSame(1, $half['meta']['lateConverted']);
        $hol = $this->getJson("/api/v1/reports/attendance/holidays?{$q}", $this->h())->json();
        $this->assertSame(self::WEEKLY_OFFS, array_column($hol['rows'], 'date'));
        $ot = $this->getJson("/api/v1/reports/attendance/overtime?{$q}", $this->h())->json();
        $this->assertSame(90, $ot['totals']['overtimeMinutes']);
        $this->assertStringContainsString('not paid', $ot['notes'][0]);
        $lv = $this->getJson("/api/v1/reports/attendance/leave?{$q}", $this->h())->json();
        $this->assertCount(1, $lv['rows']);
        $this->assertSame('Paid', $lv['rows'][0]['paidLabel']);
        $daily = $this->getJson("/api/v1/reports/attendance/daily?date=2027-03-04", $this->h())->json();
        $this->assertCount(3, $daily['rows']);
        $this->assertSame('HD', collect($daily['rows'])->firstWhere('employeeCode', 'R001')['status']);
        $annual = $this->getJson('/api/v1/reports/attendance/annual?year=2027', $this->h())->json();
        $mar = collect($annual['rows'])->first(fn ($r) => $r['employeeCode'] === 'R001' && $r['month'] === 3);
        $this->assertEquals($l['R001']['netPayable'], $mar['netPayable']);

        // Salary slip: provisional from ledger, then from the payroll line.
        $slip = $this->getJson("/api/v1/reports/attendance/salary-slip?{$q}{$emp}", $this->h())->json('slip');
        $this->assertTrue($slip['provisional']);
        $this->assertEquals($l['R001']['netPayable'], $slip['netPayable']);
        $this->generate();
        $slip = $this->getJson("/api/v1/reports/attendance/salary-slip?{$q}{$emp}", $this->h())->json('slip');
        $this->assertFalse($slip['provisional']);
        $this->assertSame('payroll_run', $slip['source']);
        $this->assertEquals($l['R001']['netPayable'], $slip['netPayable']);
        $pay = $this->getJson("/api/v1/reports/attendance/payroll?{$q}", $this->h())->json();
        $this->assertTrue($pay['meta']['run']['matchesLedger']);

        // Validation and roles.
        $this->getJson("/api/v1/reports/attendance/employee?{$q}", $this->h())->assertStatus(400);
        $this->getJson("/api/v1/reports/attendance/payroll?{$q}&employeeId=nope", $this->h())->assertNotFound();
        $this->getJson('/api/v1/reports/attendance/nope', $this->h())->assertNotFound();
        $me = Fixtures::user($this->co, 'EMPLOYEE', $this->e1);
        $this->getJson("/api/v1/reports/attendance/payroll?{$q}", $this->authHeaders($me, ['EMPLOYEE']))->assertForbidden();
    }
}
