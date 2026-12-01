<?php

namespace Tests\Unit;

use App\Services\Payroll\Exports\ExportEngine;
use App\Services\Payroll\Exports\StatutoryExports as S;
use PHPUnit\Framework\TestCase;

/** Port of apps/api/src/payroll/exports/statutory-exports.spec.ts */
class PayrollStatutoryExportsTest extends TestCase
{
    private static function line(array $over = []): array
    {
        return array_merge([
            'employeeCode' => 'E001', 'name' => 'Asha Rao', 'uan' => '100200300400', 'esicNumber' => '1234567890',
            'pan' => 'ABCDE1234F', 'bankAccount' => '000111222333', 'ifsc' => 'hdfc0001234', 'regime' => 'NEW',
            'declaredDeductions' => null, 'year' => 2026, 'month' => 6, 'lopDays' => 2, 'gross' => 30000, 'net' => 25000.5,
            'earnings' => [['code' => 'BASIC', 'amount' => 18000]],
            'deductions' => [['code' => 'PF', 'amount' => 1800], ['code' => 'TDS', 'amount' => 500]],
            'employerPfEps' => 1249.5, 'employerPfEpf' => 550.5, 'employerEsi' => 0,
            'statutory' => ['monthlyGross' => 29999.6, 'taxRegime' => 'NEW', 'pf' => ['actualWage' => 18000, 'pfWage' => 18000, 'employee' => 1800], 'esi' => null],
        ], $over);
    }

    public function test_ecr_line_has_11_whole_rupee_fields(): void
    {
        $this->assertSame(['100200300400', 'Asha Rao', '30000', '18000', '15000', '15000', '1800', '1250', '551', '2', '0'],
            explode('#~#', S::buildEcrLine(self::line())));
    }

    public function test_ecr_file_skips_no_pf_and_no_uan(): void
    {
        $noPf = self::line(['employeeCode' => 'E2', 'deductions' => [], 'employerPfEps' => 0, 'employerPfEpf' => 0, 'statutory' => null]);
        $noUan = self::line(['employeeCode' => 'E3', 'uan' => ' ']);
        $odd = self::line(['employeeCode' => 'E4', 'name' => 'A#B~C']);
        $res = S::buildEcrFile([self::line(), $noPf, $noUan, $odd]);
        $this->assertSame(2, $res['included']);
        $this->assertSame(1, $res['skippedNoPf']);
        $this->assertSame(['E3'], array_column($res['missingUan'], 'employeeCode'));
        $lines = explode("\r\n", trim($res['content']));
        $this->assertCount(2, $lines);
        $this->assertSame('A B C', explode('#~#', $lines[1])[1]);
    }

    public function test_esi_rows(): void
    {
        $esi = self::line(['lopDays' => 3, 'deductions' => [['code' => 'ESI', 'amount' => 225]], 'employerEsi' => 975,
            'statutory' => ['monthlyGross' => 20000, 'esi' => ['applicable' => true, 'employee' => 150, 'employer' => 650]]]);
        $rows = S::buildEsiRows([$esi, self::line()]);
        $this->assertCount(1, $rows);
        $this->assertEquals([
            'IP Number' => '1234567890', 'IP Name' => 'Asha Rao', 'No. of Days for which wages paid' => 27,
            'Total Monthly Wages' => 20000, 'Reason Code for Zero Working Days' => '', 'Last Working Day' => '',
            'Employee Contribution (ref)' => 150, 'Employer Contribution (ref)' => 650,
        ], $rows[0]);
    }

    public function test_bank_csv(): void
    {
        $rows = S::buildBankRows([
            self::line(['name' => 'Rao, Asha "AR"']),
            self::line(['employeeCode' => 'E9', 'bankAccount' => null]),
            self::line(['employeeCode' => 'E8', 'net' => 0]),
        ], 2026, 6);
        $this->assertCount(1, $rows);
        $this->assertSame("Employee Name,Account Number,IFSC,Net Amount,Narration\n".'"Rao, Asha ""AR""",000111222333,HDFC0001234,25000.50,Salary 06-2026',
            ExportEngine::rowsToCsv($rows));
        $this->assertSame('bank_transfer_2026-10', ExportEngine::slug('Bank transfer 2026-10'));
        $this->assertSame("'=HYPERLINK(1)", ExportEngine::csvCell('=HYPERLINK(1)'));
    }

    public function test_tds_fy_aggregation(): void
    {
        $mk = fn ($y, $m, $taxable, $tds, $code = 'E001') => self::line(['employeeCode' => $code, 'year' => $y, 'month' => $m,
            'statutory' => ['monthlyGross' => $taxable], 'deductions' => [['code' => 'TDS', 'amount' => $tds]]]);
        $rows = S::buildTdsRows([$mk(2026, 4, 50000, 1000), $mk(2026, 5, 50000, 1000), $mk(2027, 3, 60000, 1500), $mk(2026, 3, 99999, 999), $mk(2026, 4, 40000, 0, 'E002')], '2026-27');
        $this->assertCount(2, $rows);
        $r = $rows[0];
        $this->assertSame('E001', $r['Employee Code']);
        $this->assertEquals(50000, $r['Apr-2026 Taxable Gross']);
        $this->assertSame('', $r['Jun-2026 TDS']);
        $this->assertEquals(1500, $r['Mar-2027 TDS']);
        $this->assertEquals(160000, $r['Total Taxable Gross']);
        $this->assertEquals(3500, $r['Total TDS']);
        $this->assertStringContainsString('not the official form', $r['Note']);
        $this->assertEquals(0, $rows[1]['Total TDS']);
    }

    public function test_parse_financial_year(): void
    {
        $this->assertSame(2026, S::parseFinancialYear('2026-27'));
        $this->assertNull(S::parseFinancialYear('2026-28'));
        $this->assertNull(S::parseFinancialYear('26-27'));
        $this->expectException(\InvalidArgumentException::class);
        S::buildTdsRows([], 'bad');
    }

    public function test_validation(): void
    {
        $noIds = self::line(['employeeCode' => 'E5', 'uan' => null, 'pan' => '', 'bankAccount' => null, 'ifsc' => null, 'esicNumber' => null,
            'deductions' => [['code' => 'PF', 'amount' => 1800], ['code' => 'TDS', 'amount' => 500], ['code' => 'ESI', 'amount' => 100]],
            'statutory' => ['monthlyGross' => 20000, 'pf' => ['pfWage' => 15000, 'employee' => 1800], 'esi' => ['applicable' => true]]]);
        $noObligations = self::line(['employeeCode' => 'E6', 'uan' => null, 'pan' => null, 'esicNumber' => null, 'deductions' => [],
            'employerPfEps' => 0, 'employerPfEpf' => 0, 'statutory' => null]);
        $v = S::validateExportLines([self::line(), $noIds, $noObligations]);
        $this->assertSame([['employeeCode' => 'E5', 'name' => 'Asha Rao']], $v['missingUan']);
        $this->assertSame(['E5'], array_column($v['missingEsicNumber'], 'employeeCode'));
        $this->assertSame(['E5'], array_column($v['missingPan'], 'employeeCode'));
        $this->assertSame(['E5'], array_column($v['missingBank'], 'employeeCode'));
    }
}
