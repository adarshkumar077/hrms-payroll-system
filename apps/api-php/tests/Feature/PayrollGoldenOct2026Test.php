<?php

namespace Tests\Feature;

use App\Services\Ledger\MonthLedger;
use App\Services\Payroll\PayrollService;
use App\Support\Money;
use Brick\Math\BigDecimal;
use App\Support\AuthUser;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Throwable;

/**
 * GOLDEN: the Oct 2026 demo scenario (apps/api/scripts/demo/seed-demo.cjs, docs/DEMO-DATA.md) under
 * the rules approved in December 2026 (docs/ATTENDANCE-PAYROLL-RULES.md).
 *
 * Inputs are copied READ-ONLY from the demo database eitf_hrms into eitf_hrms_php_test inside the
 * test transaction. PHP generates 2026-10 and every line is checked against hand-worked figures:
 *   earnings = ROUND(gross × paidDays ÷ 31, 2)  (the client's October sheet, "Total Monthly Earnings")
 *   incentive ₹500 only with ≤2 late marks and no half day / absent / ULOB
 *   PF fixed ₹3,600 when on · TDS 1% of (earnings + incentive) · ESD ₹500 when on.
 * The payroll line must also equal the month ledger, which the Excel and dashboards use.
 * Skipped when the demo DB is unreachable (CI).
 */
class PayrollGoldenOct2026Test extends TestCase
{
    use DatabaseTransactions;

    /** code => [gross, paidDays, earnings (client sheet), incentive, pf, esd] */
    private const EXPECTED = [
        'EITF001' => [50000, 29, '46774.19', 0, 3600, 0],
        'EITF002' => [20000, 30.5, '19677.42', 0, 0, 500],
        'EITF003' => [25000, 31, '25000.00', 500, 3600, 0],
        'EITF004' => [25000, 30.5, '24596.77', 0, 3600, 0],
        'EITF005' => [25000, 29, '23387.10', 0, 3600, 0],
        'EITF006' => [25000, 31, '25000.00', 500, 3600, 0],
        'EITF007' => [22000, 27, '19161.29', 0, 0, 0],
    ];
    private function demo(): ?ConnectionInterface
    {
        $cfg = config('database.connections.pgsql');
        $cfg['database'] = env('DEMO_DB_DATABASE', 'eitf_hrms');
        config(['database.connections.demo_readonly' => $cfg]);
        try {
            $c = DB::connection('demo_readonly');
            $c->statement('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY');
            $c->select('select 1');

            return $c;
        } catch (Throwable) {
            return null;
        }
    }

    /** Copy rows (SELECT on the demo DB) into the same test-DB table, columns intersected. */
    private function copy(ConnectionInterface $demo, string $table, string $where, array $bindings = [], array $override = []): array
    {
        $rows = $demo->select("select * from \"{$table}\" where {$where}", $bindings);
        $cols = array_flip(array_map(fn ($r) => $r->column_name, DB::select(
            'select column_name from information_schema.columns where table_schema = current_schema() and table_name = ?', [$table])));
        $out = [];
        foreach ($rows as $r) {
            $row = array_intersect_key(array_merge((array) $r, $override), $cols);
            DB::table($table)->insert($row);
            $out[] = $row;
        }

        return $out;
    }

    public function test_oct_2026_demo_payroll_matches_node_to_the_paisa(): void
    {
        $demo = $this->demo();
        if (! $demo) {
            $this->markTestSkipped('Demo database eitf_hrms not reachable (golden test needs the demo data).');
        }
        $run = $demo->selectOne('select r.* from payroll_runs r where r.year = 2026 and r.month = 10 order by r.created_at limit 1');
        if (! $run) {
            $this->markTestSkipped('No 2026-10 payroll run in the demo database (run npm run demo:seed).');
        }
        $companyId = $run->company_id;
        $asOf = $run->generated_at;
        $c = [$companyId];

        $this->copy($demo, 'companies', 'id = ?', $c);
        $this->copy($demo, 'company_settings', 'company_id = ?', $c);
        $this->copy($demo, 'statutory_rule_sets', 'company_id = ?', $c);
        $employees = $this->copy($demo, 'employees', 'company_id = ?', $c, ['reporting_to_id' => null]);
        foreach ($demo->select('select id, reporting_to_id from employees where company_id = ? and reporting_to_id is not null', $c) as $e) {
            DB::table('employees')->where('id', $e->id)->update(['reporting_to_id' => $e->reporting_to_id]);
        }
        $emp = 'employee_id in (select id from employees where company_id = ?)';
        $this->copy($demo, 'employee_payroll_configs', $emp, $c);
        $this->copy($demo, 'salary_components', 'company_id = ?', $c);
        $this->copy($demo, 'employee_salary_structures', 'company_id = ?', $c);
        $this->copy($demo, 'employee_salary_lines', 'structure_id in (select id from employee_salary_structures where company_id = ?)', $c);
        $this->copy($demo, 'attendance_records', "company_id = ? and date between '2026-04-01' and '2026-10-31'", $c);
        $this->copy($demo, 'holidays', 'company_id = ?', $c);
        $this->copy($demo, 'leave_types', 'company_id = ?', $c);
        $this->copy($demo, 'leave_applications', "company_id = ? and from_date <= '2026-10-31' and to_date >= '2026-04-01'", $c);
        // State as of Node's generation: only rows that existed then (status as stored today).
        $this->copy($demo, 'loan_advances', 'company_id = ? and created_at <= ?', [$companyId, $asOf]);
        $this->copy($demo, 'loan_emi_schedules', 'loan_advance_id in (select id from loan_advances where company_id = ? and created_at <= ?)', [$companyId, $asOf]);
        $this->copy($demo, 'reimbursement_claims', 'company_id = ? and created_at <= ?', [$companyId, $asOf]);
        $this->copy($demo, 'employee_tax_opening_balances', 'company_id = ? and created_at <= ?', [$companyId, $asOf]);
        $priorRuns = $this->copy($demo, 'payroll_runs', "company_id = ? and status in ('APPROVED','LOCKED') and ((year = 2026 and month between 4 and 9))", $c);
        if ($priorRuns) {
            $this->copy($demo, 'payroll_lines', 'payroll_run_id in (select id from payroll_runs where company_id = ? and year = 2026 and month between 4 and 9)', $c);
        }
        $this->assertSame(0, (int) $demo->selectOne(
            'select count(*) n from asset_damage_charges where employee_id in (select id from employees where company_id = ?)', $c)->n,
            'golden fixture does not copy asset damage charges');

        $user = new AuthUser('golden-test', $companyId, null, null, 'Golden', ['SUPER_ADMIN'], null, [], false, 'ACTIVE');
        $phpRun = app(PayrollService::class)->generate($user, 2026, 10);

        $actual = collect(DB::select('select l.*, e.employee_code from payroll_lines l join employees e on e.id = l.employee_id where l.payroll_run_id = ? order by e.employee_code', [$phpRun->id]))
            ->keyBy('employee_code');
        $ledgers = collect(app(MonthLedger::class)->forCompany($companyId, 2026, 10))->keyBy(fn ($l) => $l['employee']['code']);
        $this->assertCount(count(self::EXPECTED), $actual, 'one line per active employee');

        $report = [];
        $total = BigDecimal::zero();
        foreach (self::EXPECTED as $code => [$gross, $paidDays, $earn, $incentive, $pf, $esd]) {
            $act = $actual[$code] ?? null;
            $this->assertNotNull($act, "PHP line for {$code}");
            $l = $ledgers[$code];
            $earnings = collect(json_decode($act->earnings_json, true))->keyBy('code');
            $deductions = collect(json_decode($act->deductions_json, true))->keyBy('code');

            $this->assertEquals($paidDays, (float) $act->attendance_days, "{$code} paid days");
            $this->assertSame($earn, Money::toFixed2($l['earnings']['base']), "{$code} earnings (client sheet)");
            $this->assertEquals($gross, $earnings['SALARY']['amount'], "{$code} salary line");
            $lop = Money::sub($gross, $earn);
            $this->assertEquals(Money::toNumber($lop), $deductions['LOP']['amount'] ?? 0, "{$code} loss of pay = gross - earnings");
            $this->assertEquals($incentive, $earnings['INCENTIVE']['amount'] ?? 0, "{$code} incentive");
            $this->assertEquals($pf, $deductions['PF']['amount'] ?? 0, "{$code} PF fixed");
            $this->assertEquals($esd, $deductions['ESD']['amount'] ?? 0, "{$code} security deposit");
            $tds = Money::round2(Money::percentOf(Money::add($earn, $incentive), 1));
            $this->assertEquals(Money::toNumber($tds), $deductions['TDS']['amount'] ?? 0, "{$code} TDS 1% of earnings + incentive");
            $this->assertSame(Money::toFixed2($l['netPayable']), (string) $act->net_pay, "{$code} payroll net = ledger net");

            $total = $total->plus((string) $act->net_pay);
            $report[] = sprintf('%s earn %s ded %s net %s', $code, $earn, $act->total_deductions, $act->net_pay);
        }

        $dbTotal = DB::selectOne('select sum(net_pay)::text as t from payroll_lines where payroll_run_id = ?', [$phpRun->id])->t;
        $this->assertSame((string) $total, $dbTotal);

        // The monthly Excel workbook (formulas, calculated by PhpSpreadsheet) equals the payroll run.
        $reports = app(\App\Services\Reports\AttendanceReports::class);
        $xlsx = (new \App\Services\Reports\MonthlyWorkbook)->build('EITF', 2026, 10, $reports->ledgers($companyId, 2026, 10), $reports->payrollRun($companyId, 2026, 10));
        $f = tempnam(sys_get_temp_dir(), 'gold').'.xlsx';
        file_put_contents($f, $xlsx);
        $sum = \PhpOffice\PhpSpreadsheet\IOFactory::load($f)->getSheetByName('Summary');
        @unlink($f);
        $cells = [];
        for ($r = 1; $r <= $sum->getHighestRow(); $r++) {
            $cells[(string) $sum->getCell("A{$r}")->getValue()] = $r;
        }
        foreach (array_keys(self::EXPECTED) as $code) {
            $this->assertEqualsWithDelta((float) $actual[$code]->net_pay, $sum->getCell('Q'.$cells[$code])->getCalculatedValue(), 0.001, "{$code} workbook net");
        }
        $this->assertEqualsWithDelta((float) $dbTotal, $sum->getCell('Q'.$cells['TOTAL'])->getCalculatedValue(), 0.001, 'workbook total = run');
        $this->assertSame('YES', $sum->getCell('D'.$cells['Matches payroll'])->getCalculatedValue());
        fwrite(STDERR, "\n[golden Oct 2026] ".implode(' | ', $report)." | TOTAL NET {$dbTotal}\n");
    }
}
