<?php

namespace Tests\Feature;

use App\Services\Payroll\PayrollService;
use App\Support\AuthUser;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Throwable;

/**
 * GOLDEN: the Oct 2026 demo scenario (apps/api/scripts/demo/seed-demo.cjs, docs/DEMO-DATA.md).
 * The inputs are copied READ-ONLY from the demo database eitf_hrms (company, settings, rule sets,
 * employees, payroll configs / structures, October attendance, and loans / reimbursements /
 * opening balances as they stood when Node generated the run) into eitf_hrms_php_test inside this
 * test's transaction. PHP then generates 2026-10 and every line must equal, to the paisa, the
 * payroll_lines Node stored for that run; total net pay must be 166,096.77.
 * Skipped when the demo DB is unreachable (CI).
 */
class PayrollGoldenOct2026Test extends TestCase
{
    use DatabaseTransactions;

    private const TOTAL_NET = '166096.77';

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
        $this->copy($demo, 'attendance_records', "company_id = ? and date between '2026-10-01' and '2026-10-31'", $c);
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

        $expected = $demo->select('select l.*, e.employee_code from payroll_lines l join employees e on e.id = l.employee_id where l.payroll_run_id = ? order by e.employee_code', [$run->id]);
        $actual = collect(DB::select('select l.*, e.employee_code from payroll_lines l join employees e on e.id = l.employee_id where l.payroll_run_id = ? order by e.employee_code', [$phpRun->id]))
            ->keyBy('employee_code');
        $this->assertCount(count($expected), $actual, 'one line per active employee');

        $report = [];
        foreach ($expected as $exp) {
            $act = $actual[$exp->employee_code] ?? null;
            $this->assertNotNull($act, "PHP line for {$exp->employee_code}");
            foreach (['gross_earnings', 'total_deductions', 'net_pay', 'employer_pf_eps', 'employer_pf_epf', 'employer_esi'] as $col) {
                $this->assertSame((string) $exp->$col, (string) $act->$col, "{$exp->employee_code} {$col}");
            }
            $this->assertEquals((float) $exp->lop_days, (float) $act->lop_days, "{$exp->employee_code} lop_days");
            $this->assertEquals((float) $exp->attendance_days, (float) $act->attendance_days, "{$exp->employee_code} attendance_days");
            $this->assertEquals(json_decode($exp->earnings_json, true), json_decode($act->earnings_json, true), "{$exp->employee_code} earnings");
            $this->assertEquals(json_decode($exp->deductions_json, true), json_decode($act->deductions_json, true), "{$exp->employee_code} deductions");
            $this->assertEquals(json_decode((string) $exp->statutory_json, true), json_decode((string) $act->statutory_json, true), "{$exp->employee_code} statutory_json");
            $report[] = sprintf('%s gross %s ded %s net %s', $exp->employee_code, $act->gross_earnings, $act->total_deductions, $act->net_pay);
        }

        $total = DB::selectOne('select sum(net_pay)::text as t from payroll_lines where payroll_run_id = ?', [$phpRun->id])->t;
        $this->assertSame(self::TOTAL_NET, $total);
        fwrite(STDERR, "\n[golden Oct 2026] ".implode(' | ', $report)." | TOTAL NET {$total}\n");
    }
}
