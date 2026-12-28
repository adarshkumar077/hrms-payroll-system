<?php

namespace Tests\Unit;

use App\Services\Payroll\Statutory\Common;
use App\Services\Payroll\Statutory\Contributions;
use App\Services\Payroll\Statutory\Defaults;
use App\Services\Payroll\Statutory\IncomeTax;
use App\Services\Payroll\Statutory\Prior;
use App\Services\Payroll\Statutory\RulesParser;
use App\Services\Payroll\Statutory\StatutoryRulesError;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * Port of apps/api/src/payroll/statutory/contributions.spec.ts and income-tax.spec.ts
 * (golden values computed independently with Python decimal by the Node authors).
 */
class PayrollStatutoryTest extends TestCase
{
    private array $rules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rules = Defaults::rules('2026-27');
    }

    private static function n(BigDecimal $d): float
    {
        return $d->toFloat();
    }

    // ---------------------------------------------------------------- PF / ESI / PT

    private function pf(float|int $basic, ?bool $restrict = null): array
    {
        $r = Contributions::computePf($basic, $this->rules, $restrict);

        return ['wage' => self::n($r['pfWage']), 'employee' => self::n($r['employee']), 'eps' => self::n($r['employerEps']), 'epf' => self::n($r['employerEpf']), 'employer' => self::n($r['employerTotal'])];
    }

    public function test_pf(): void
    {
        $this->assertEquals(['wage' => 12000, 'employee' => 1440, 'eps' => 1000, 'epf' => 440, 'employer' => 1440], $this->pf(12000));
        $this->assertEquals(['wage' => 15000, 'employee' => 1800, 'eps' => 1250, 'epf' => 550, 'employer' => 1800], $this->pf(15000));
        $this->assertEquals(['wage' => 15000, 'employee' => 1800, 'eps' => 1250, 'epf' => 550, 'employer' => 1800], $this->pf(40000));
        $this->assertEquals(['wage' => 40000, 'employee' => 4800, 'eps' => 1250, 'epf' => 3550, 'employer' => 4800], $this->pf(40000, false));
        $companyOff = $this->rules;
        $companyOff['pf']['restrictToWageCeiling'] = false;
        $this->assertEquals(4800, self::n(Contributions::computePf(40000, $companyOff)['employee']));
        $zero = ['wage' => 0, 'employee' => 0, 'eps' => 0, 'epf' => 0, 'employer' => 0];
        $this->assertEquals($zero, $this->pf(0));
        $this->assertEquals($zero, $this->pf(-5));
    }

    private function esi(float|int $gross, ?bool $periodEligible = null): array
    {
        $r = Contributions::computeEsi($gross, $this->rules, $periodEligible);

        return ['applicable' => $r['applicable'], 'employee' => self::n($r['employee']), 'employer' => self::n($r['employer']), 'basis' => $r['basis']];
    }

    public function test_esi_thresholds_and_contribution_period(): void
    {
        $this->assertEquals(['applicable' => true, 'employee' => 150, 'employer' => 650, 'basis' => 'THRESHOLD'], $this->esi(20000));
        $this->assertEquals(['applicable' => true, 'employee' => 158, 'employer' => 683, 'basis' => 'THRESHOLD'], $this->esi(21000));
        $this->assertEquals(['applicable' => false, 'employee' => 0, 'employer' => 0, 'basis' => 'THRESHOLD'], $this->esi(21001));
        $this->assertEquals(['applicable' => true, 'employee' => 115, 'employer' => 499, 'basis' => 'THRESHOLD'], $this->esi(15333));
        $this->assertEquals(['applicable' => true, 'employee' => 180, 'employer' => 780, 'basis' => 'CONTRIBUTION_PERIOD'], $this->esi(24000, true));
        $this->assertEquals(['applicable' => false, 'employee' => 0, 'employer' => 0, 'basis' => 'THRESHOLD'], $this->esi(24000, null));
        $this->assertFalse($this->esi(0)['applicable']);
    }

    private function pt(string $state, float|int $gross, int $month = 6, ?string $gender = null): float
    {
        return self::n(Contributions::computePt($gross, $state, $month, $this->rules, $gender)['amount']);
    }

    public function test_pt_states(): void
    {
        foreach (Defaults::PT_STATE_CODES as $code) {
            $this->assertArrayHasKey($code, $this->rules['professionalTax']);
        }
        $this->assertEquals(0, $this->pt('NONE', 100000));
        $this->assertEquals(0, $this->pt('XX', 100000));
        $this->assertFalse(Contributions::computePt(1, 'XX', 1, $this->rules)['known']);
        $this->assertEquals(0, $this->pt('', 100000));
    }

    public function test_pt_maharashtra(): void
    {
        $this->assertEquals(0, $this->pt('MH', 7500));
        $this->assertEquals(175, $this->pt('MH', 7501));
        $this->assertEquals(175, $this->pt('MH', 10000));
        $this->assertEquals(200, $this->pt('MH', 10001));
        $this->assertEquals(300, $this->pt('MH', 50000, 2));
        $this->assertEquals(175, $this->pt('MH', 9000, 2));
        $this->assertEquals(0, $this->pt('MH', 20000, 6, 'Female'));
        $this->assertEquals(200, $this->pt('MH', 25001, 6, 'F'));
        $this->assertEquals(300, $this->pt('MH', 25001, 2, 'FEMALE'));
    }

    public function test_pt_other_states(): void
    {
        $this->assertEquals(0, $this->pt('KA', 24999));
        $this->assertEquals(200, $this->pt('KA', 25000));
        $this->assertEquals(300, $this->pt('KA', 80000, 2));
        foreach ([[10000, 0], [12000, 110], [20000, 130], [30000, 150], [40001, 200]] as [$g, $a]) {
            $this->assertEquals($a, $this->pt('WB', $g));
        }
        foreach ([[3500, 0], [4000, 30], [6000, 70.83], [9000, 155], [12000, 170.83], [50000, 208.33]] as [$g, $a]) {
            $this->assertEquals($a, $this->pt('TN', $g));
        }
        foreach (['TS', 'AP'] as $s) {
            $this->assertEquals(0, $this->pt($s, 15000));
            $this->assertEquals(150, $this->pt($s, 18000));
            $this->assertEquals(200, $this->pt($s, 20001));
        }
        $this->assertEquals(0, $this->pt('GJ', 11999));
        $this->assertEquals(200, $this->pt('GJ', 12000));
        $this->assertEquals(200, $this->pt('GJ', 90000, 2));
    }

    // ---------------------------------------------------------------- income tax

    private function tax(string $regime, float|int $taxable): array
    {
        $t = IncomeTax::computeAnnualTax($regime, $taxable, $this->rules);

        return ['slab' => self::n($t['slabTax']), 'rebate' => self::n($t['rebate']), 'surcharge' => self::n($t['surcharge']), 'cess' => self::n($t['cess']), 'total' => self::n($t['totalTax'])];
    }

    public function test_defaults_validate_and_bad_tables_are_rejected(): void
    {
        foreach (['2025-26', '2026-27'] as $fy) {
            $r = RulesParser::parse(json_decode(json_encode(Defaults::rules($fy)), true));
            $this->assertSame($fy, $r['financialYear']);
            $this->assertTrue($r['verifyWithCA']);
            $this->assertEquals(json_decode(json_encode(Defaults::rules($fy)), true), $r);
        }
        $bad = json_decode(json_encode($this->rules), true);
        $bad['incomeTax']['regimes']['NEW']['slabs'] = [['upTo' => 800000, 'rate' => 5], ['upTo' => 400000, 'rate' => 0], ['upTo' => null, 'rate' => 30]];
        $this->assertThrows(fn () => RulesParser::parse($bad));
        $bad2 = json_decode(json_encode($this->rules), true);
        $bad2['pf']['employeePercent'] = 'twelve';
        $this->assertThrows(fn () => RulesParser::parse($bad2));
        $this->assertThrows(fn () => RulesParser::parse(['financialYear' => '2026'] + $this->rules));
    }

    private function assertThrows(callable $fn): void
    {
        try {
            $fn();
            $this->fail('expected StatutoryRulesError');
        } catch (StatutoryRulesError) {
            $this->assertTrue(true);
        }
    }

    public function test_new_regime(): void
    {
        $this->assertEquals(['slab' => 15000, 'rebate' => 15000, 'surcharge' => 0, 'cess' => 0, 'total' => 0], $this->tax('NEW', 700000));
        $this->assertEquals(['slab' => 60000, 'rebate' => 60000, 'surcharge' => 0, 'cess' => 0, 'total' => 0], $this->tax('NEW', 1200000));
        $this->assertEquals(['slab' => 61500, 'rebate' => 51500, 'surcharge' => 0, 'cess' => 400, 'total' => 10400], $this->tax('NEW', 1210000));
        $this->assertEquals(['slab' => 105000, 'rebate' => 0, 'surcharge' => 0, 'cess' => 4200, 'total' => 109200], $this->tax('NEW', 1500000));
        $this->assertEquals(['slab' => 480000, 'rebate' => 0, 'surcharge' => 0, 'cess' => 19200, 'total' => 499200], $this->tax('NEW', 3000000));
        $this->assertEquals(['slab' => 1380000, 'rebate' => 0, 'surcharge' => 138000, 'cess' => 60720, 'total' => 1578720], $this->tax('NEW', 6000000));
        $this->assertEquals(['slab' => 1083000, 'rebate' => 0, 'surcharge' => 7000, 'cess' => 43600, 'total' => 1133600], $this->tax('NEW', 5010000));
        $this->assertEquals(['slab' => 3180000, 'rebate' => 0, 'surcharge' => 477000, 'cess' => 146280, 'total' => 3803280], $this->tax('NEW', 12000000));
    }

    public function test_old_regime(): void
    {
        $this->assertEquals(['slab' => 12500, 'rebate' => 12500, 'surcharge' => 0, 'cess' => 0, 'total' => 0], $this->tax('OLD', 500000));
        $taxable = IncomeTax::computeTaxableIncome('OLD', 800000, $this->rules, 150000);
        $this->assertEquals(600000, self::n($taxable));
        $this->assertEquals(['slab' => 32500, 'rebate' => 0, 'surcharge' => 0, 'cess' => 1300, 'total' => 33800], $this->tax('OLD', self::n($taxable)));
        $this->assertEquals(['slab' => 262500, 'rebate' => 0, 'surcharge' => 0, 'cess' => 10500, 'total' => 273000], $this->tax('OLD', 1500000));
        $this->assertEquals(['slab' => 1315500, 'rebate' => 0, 'surcharge' => 7000, 'cess' => 52900, 'total' => 1375400], $this->tax('OLD', 5010000));
        $this->assertEquals(['slab' => 17812500, 'rebate' => 0, 'surcharge' => 6590625, 'cess' => 976125, 'total' => 25379250], $this->tax('OLD', 60000000));
    }

    public function test_taxable_income(): void
    {
        $this->assertEquals(1200000, self::n(IncomeTax::computeTaxableIncome('NEW', 1275000, $this->rules, 150000)));
        $this->assertEquals(0, self::n(IncomeTax::computeTaxableIncome('OLD', 40000, $this->rules)));
        $this->assertEquals(597500, self::n(IncomeTax::computeTaxableIncome('OLD', 800000, $this->rules, 150000, 2500)));
    }

    public function test_fy_helpers(): void
    {
        $this->assertSame('2025-26', Common::financialYearOf(2026, 3));
        $this->assertSame('2026-27', Common::financialYearOf(2026, 4));
        $this->assertSame('2099-00', Common::financialYearOf(2099, 12));
        $this->assertSame(0, Common::fyMonthIndex(4));
        $this->assertSame(11, Common::fyMonthIndex(3));
        $this->assertSame(12, Common::monthsRemainingInFy(4));
        $this->assertSame(6, Common::monthsRemainingInFy(10));
        $this->assertSame(1, Common::monthsRemainingInFy(3));
        $this->assertSame([], Common::priorMonthsInFy(2026, 4));
        $p = Common::priorMonthsInFy(2027, 2);
        $this->assertSame(['year' => 2026, 'month' => 4], $p[0]);
        $this->assertSame(['year' => 2027, 'month' => 1], end($p));
        $this->assertCount(10, $p);
        $this->assertSame([], Common::priorMonthsInEsiPeriod(2026, 4));
        $this->assertSame([['year' => 2026, 'month' => 4], ['year' => 2026, 'month' => 5]], Common::priorMonthsInEsiPeriod(2026, 6));
        $this->assertSame([['year' => 2026, 'month' => 10], ['year' => 2026, 'month' => 11], ['year' => 2026, 'month' => 12]], Common::priorMonthsInEsiPeriod(2027, 1));
    }

    public function test_projection_and_monthly_tds(): void
    {
        $p = IncomeTax::projectAnnualIncome(150000, 10, 750000);
        $this->assertSame(6, $p['monthsRemaining']);
        $this->assertEquals(1650000, self::n($p['projectedAnnualGross']));

        $r = IncomeTax::computeMonthlyTds(['regime' => 'NEW', 'rules' => $this->rules, 'month' => 10, 'monthlyTaxableGross' => 150000, 'priorTaxableGross' => 750000, 'priorTdsDeducted' => 30000]);
        $this->assertEquals(1650000, self::n($r['projectedAnnualGross']));
        $this->assertEquals(1575000, self::n($r['annualTax']['taxableIncome']));
        $this->assertEquals(120900, self::n($r['annualTax']['totalTax']));
        $this->assertEquals(15150, self::n($r['monthlyTds']));

        $r = IncomeTax::computeMonthlyTds(['regime' => 'OLD', 'rules' => $this->rules, 'month' => 1, 'monthlyTaxableGross' => 80000, 'priorTaxableGross' => 720000,
            'priorTdsDeducted' => 40000, 'declaredDeductions' => 150000, 'monthlyProfessionalTax' => 200, 'priorProfessionalTax' => 1800]);
        $this->assertEquals(757600, self::n($r['annualTax']['taxableIncome']));
        $this->assertEquals(66580.8, self::n($r['annualTax']['totalTax']));
        $this->assertEquals(8860, self::n($r['monthlyTds']));

        $r = IncomeTax::computeMonthlyTds(['regime' => 'NEW', 'rules' => $this->rules, 'month' => 12, 'monthlyTaxableGross' => 50000, 'priorTaxableGross' => 400000, 'priorTdsDeducted' => 9000]);
        $this->assertEquals(0, self::n($r['monthlyTds']));
        $this->assertEquals(0, self::n(IncomeTax::computeMonthlyTds(['regime' => 'NEW', 'rules' => $this->rules, 'month' => 4, 'monthlyTaxableGross' => 100000])['monthlyTds']));
        $this->assertEquals(24375, self::n(IncomeTax::computeMonthlyTds(['regime' => 'NEW', 'rules' => $this->rules, 'month' => 4, 'monthlyTaxableGross' => 200000])['monthlyTds']));
    }

    public function test_summarize_prior_payroll(): void
    {
        $s = Prior::summarize([
            ['year' => 2026, 'month' => 4, 'earnings' => [['code' => 'BASIC', 'amount' => 20000]],
                'deductions' => [['code' => 'TDS', 'amount' => 100], ['code' => 'PT', 'amount' => 200]],
                'grossEarnings' => 20000, 'statutory' => ['monthlyGross' => 20000, 'esi' => ['applicable' => true]]],
            ['year' => 2026, 'month' => 5, 'earnings' => [['code' => 'BASIC', 'amount' => 25000], ['code' => 'REIMB', 'amount' => 1000]],
                'deductions' => [['code' => 'TDS', 'amount' => 150.5]], 'grossEarnings' => 26000, 'statutory' => null],
        ], [['year' => 2026, 'month' => 4], ['year' => 2026, 'month' => 5]]);
        $this->assertEquals(45000, self::n($s['priorTaxableGross']));
        $this->assertEquals(250.5, self::n($s['priorTdsDeducted']));
        $this->assertEquals(200, self::n($s['priorProfessionalTax']));
        $this->assertTrue($s['esiPeriodEligible']);
        $this->assertNull(Prior::summarize([], [])['esiPeriodEligible']);
    }
}
