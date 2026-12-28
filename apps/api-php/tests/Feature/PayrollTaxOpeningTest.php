<?php

namespace Tests\Feature;

use App\Models\EmployeePayrollConfig;
use App\Models\EmployeeTaxOpeningBalance;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Fixtures;
use Tests\TestCase;

/**
 * Port of apps/api/src/payroll/tax-opening/tax-opening.integration.spec.ts: mid-year go-live —
 * December TDS projects the whole year (opening + Dec–Mar) and subtracts opening TDS.
 */
class PayrollTaxOpeningTest extends TestCase
{
    use DatabaseTransactions;

    public function test_opening_balances_feed_the_tds_projection(): void
    {
        $co = Fixtures::company(['name' => 'Opening Co']);
        $a = Fixtures::employee($co, ['first_name' => 'OpenA']);
        $b = Fixtures::employee($co, ['first_name' => 'OpenB']);
        $off = ['enabled' => false, 'mode' => 'statutory'];
        foreach ([$a, $b] as $e) {
            EmployeePayrollConfig::create([
                'company_id' => $co->id, 'employee_id' => $e->id, 'gross_monthly' => 150000, 'effective_from' => '2026-04-01',
                'config_json' => ['allowances' => ['custom' => []], 'deductions' => [
                    'pf' => $off, 'esi' => $off, 'tds' => ['enabled' => true, 'mode' => 'statutory'],
                    'professionalTax' => ['enabled' => false, 'amount' => 0], 'esd' => ['enabled' => false], 'custom' => [],
                ]],
            ]);
        }
        foreach ([$a, $b] as $e) {
            Fixtures::presentAllMonth($co, $e, 2026, 12);
        }
        \App\Services\Ledger\MonthLedger::$todayOverride = '2099-12-31';
        $sa = $this->authHeaders(Fixtures::user($co, 'SUPER_ADMIN'));
        $url = '/api/v1/payroll/tax-opening-balances';

        $this->putJson($url, ['financialYear' => '2026-28', 'source' => 'x source', 'rows' => []], $sa)->assertStatus(400)
            ->assertJsonPath('message', 'financialYear must look like 2026-27.');
        $r = $this->putJson($url, ['financialYear' => '2026-27', 'source' => 'Apr–Nov 2026 old payroll', 'rows' => [
            ['employeeCode' => 'NOPE', 'taxableGross' => 1, 'tdsDeducted' => 0],
            ['employeeCode' => $a->employee_code, 'taxableGross' => -5, 'tdsDeducted' => 0],
            ['employeeCode' => $b->employee_code, 'taxableGross' => 100, 'tdsDeducted' => 500],
        ]], $sa)->assertOk();
        $r->assertJsonPath('saved', false);
        $this->assertSame([1, 2, 3], array_column($r->json('errors'), 'row'));
        $this->putJson($url, ['financialYear' => '2026-27', 'source' => 'dry run test', 'dryRun' => true,
            'rows' => [['employeeCode' => $a->employee_code, 'taxableGross' => 1200000, 'tdsDeducted' => 90000]]], $sa)
            ->assertOk()->assertJsonPath('saved', false);
        $this->assertSame(0, EmployeeTaxOpeningBalance::where('company_id', $co->id)->count());

        $this->putJson($url, ['financialYear' => '2026-27', 'source' => 'Apr–Nov 2026 old payroll (test)',
            'rows' => [['employeeCode' => $a->employee_code, 'taxableGross' => '12,00,000', 'tdsDeducted' => 90000, 'professionalTax' => 0]]], $sa)
            ->assertOk()->assertJsonPath('saved', true)->assertJsonPath('errors', []);

        $run = $this->postJson('/api/v1/payroll/generate', ['year' => 2026, 'month' => 12], $sa)->assertStatus(201)->json();
        $tds = fn ($id) => collect($run['lines'])->firstWhere('employeeId', $id)['statutoryJson']['tds'];
        $ta = $tds($a->id);
        $tb = $tds($b->id);
        $this->assertSame(4, $tb['monthsRemaining']);
        $this->assertEquals(600000, $tb['projectedAnnualGross']);
        $this->assertEquals(0, $tb['priorTdsDeducted']);
        $this->assertEquals(1800000, $ta['projectedAnnualGross']);
        $this->assertEquals(90000, $ta['priorTdsDeducted']);
        $this->assertLessThanOrEqual(1, abs($ta['monthlyTds'] - max(0, ($ta['annualTax'] - 90000) / 4)));
        $this->assertGreaterThan($tb['annualTax'], $ta['annualTax']);

        \App\Services\Ledger\MonthLedger::$todayOverride = null;
        $listed = $this->getJson("{$url}?financialYear=2026-27", $sa)->assertOk();
        $listed->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.tdsDeducted', 90000)->assertJsonPath('rows.0.taxableGross', 1200000);
        $id = $listed->json('rows.0.id');
        $this->deleteJson("{$url}/{$id}", [], $sa)->assertOk()->assertJsonPath('ok', true);
        $this->deleteJson("{$url}/{$id}", [], $sa)->assertStatus(400)->assertJsonPath('message', 'Opening balance not found.');
    }
}
