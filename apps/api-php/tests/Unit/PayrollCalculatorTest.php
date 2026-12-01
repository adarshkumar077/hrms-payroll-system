<?php

namespace Tests\Unit;

use App\Services\Payroll\PayrollCalculator as C;
use App\Services\Payroll\Statutory\Defaults;
use App\Support\Money as M;
use Tests\TestCase;

/**
 * Port of apps/api/src/payroll/payroll-calculator.spec.ts. Golden values were computed
 * independently (Python decimal, ROUND_HALF_UP) by the Node authors.
 */
class PayrollCalculatorTest extends TestCase
{
    private const BASIC = 33333.33;

    public function test_calendar_days(): void
    {
        $this->assertSame(31, C::calendarDaysInMonth(2026, 1));
        $this->assertSame(30, C::calendarDaysInMonth(2026, 4));
        $this->assertSame(28, C::calendarDaysInMonth(2026, 2));
        $this->assertSame(29, C::calendarDaysInMonth(2028, 2));
    }

    public function test_per_day_salary_for_an_odd_basic(): void
    {
        $this->assertEquals(1075.27, C::calcDailySalary(self::BASIC, 31));
        $this->assertEquals(1111.11, C::calcDailySalary(self::BASIC, 30));
        $this->assertEquals(1190.48, C::calcDailySalary(self::BASIC, 28));
        $this->assertEquals(1149.43, C::calcDailySalary(self::BASIC, 29));
        $this->assertEquals(0, C::calcDailySalary(self::BASIC, 0));
        $this->assertEquals(1000, C::calcDailySalary(self::BASIC, 30, 999.995));
    }

    public function test_lop_proration_rounds_once(): void
    {
        $this->assertEquals(1075.27, C::calcProratedAmount(self::BASIC, 1, 31));
        $this->assertEquals(2688.17, C::calcProratedAmount(self::BASIC, 2.5, 31));
        $this->assertEquals(3333.33, C::calcProratedAmount(self::BASIC, 3, 30));
        $this->assertEquals(1190.48, C::calcProratedAmount(self::BASIC, 1, 28));
        $this->assertEquals(2380.95, C::calcProratedAmount(self::BASIC, 2, 28));
        $this->assertEquals(self::BASIC, C::calcProratedAmount(self::BASIC, 31, 31));
        $this->assertEquals(self::BASIC, C::calcProratedAmount(self::BASIC, 28, 28));
        $this->assertEquals(0, C::calcProratedAmount(self::BASIC, 1, 0));
    }

    public function test_daily_earnings_half_day_rounds_half_up(): void
    {
        $daily = C::calcDailySalary(self::BASIC, 31);
        $this->assertEquals(1075.27, C::calcDailyEarning('P', $daily)['amount']);
        $this->assertEquals(537.64, C::calcDailyEarning('HD', $daily)['amount']);
        $this->assertEquals(-1075.27, C::calcDailyEarning('A', $daily)['amount']);
        $this->assertEquals(2150.54, C::calcDailyEarning('WO', $daily, ['workedOnWeekOff' => true])['amount']);
        $this->assertEquals(0, C::calcDailyEarning('PH', $daily, ['holidayPaid' => false])['amount']);
    }

    public function test_manual_overrides_percent_and_fixed(): void
    {
        $config = C::defaultPayrollConfigJson();
        $config['deductions']['pf'] = ['enabled' => true, 'mode' => 'percent', 'value' => 12];
        $p = C::calcPayrollPreview(self::BASIC, $config);
        $this->assertEquals(4000, $p['pf']);
        $this->assertEquals(0, $p['employerPfEps']);
        $this->assertEquals(0, $p['tds']);
        $this->assertSame('statutory', $p['statutory']['modes']['tds']);

        $config['deductions']['pf'] = ['enabled' => true, 'mode' => 'fixed', 'value' => 3600];
        $config['deductions']['tds'] = ['enabled' => true, 'mode' => 'fixed', 'value' => 1234.565];
        $q = C::calcPayrollPreview(self::BASIC, $config);
        $this->assertEquals(3600, $q['pf']);
        $this->assertEquals(1234.57, $q['tds']);
        $this->assertNull($q['statutory']['tds']);
    }

    public function test_legacy_config_json_migrates(): void
    {
        $legacy = [
            'allowances' => C::defaultPayrollConfigJson()['allowances'],
            'deductions' => [
                'pf' => ['enabled' => true, 'mode' => 'fixed', 'value' => 3600],
                'tds' => ['enabled' => true, 'mode' => 'percent', 'value' => 1],
                'esd' => ['enabled' => false, 'amount' => 500],
                'professionalTax' => ['enabled' => true, 'amount' => 200],
                'custom' => [],
            ],
        ];
        $c = C::normalizePayrollConfig($legacy);
        $this->assertEquals(['enabled' => true, 'mode' => 'fixed', 'value' => 3600], $c['deductions']['pf']);
        $this->assertEquals(['enabled' => true, 'mode' => 'statutory'], $c['deductions']['tds']);
        $this->assertEquals(['enabled' => true, 'amount' => 200, 'mode' => 'fixed'], $c['deductions']['professionalTax']);
        $this->assertEquals(['enabled' => false, 'mode' => 'statutory'], $c['deductions']['esi']);
        $legacy['deductions']['professionalTax'] = ['enabled' => true, 'amount' => 0];
        $this->assertSame('statutory', C::normalizePayrollConfig($legacy)['deductions']['professionalTax']['mode']);
    }

    public function test_statutory_preview_pf_esi_mh_february_pt(): void
    {
        $config = C::defaultPayrollConfigJson();
        $config['deductions']['pf'] = ['enabled' => true, 'mode' => 'statutory'];
        $config['deductions']['esi'] = ['enabled' => true, 'mode' => 'statutory'];
        $ctx = ['rules' => Defaults::rules('2026-27'), 'year' => 2027, 'month' => 2, 'taxRegime' => 'NEW', 'ptState' => 'MH'];
        $p = C::calcPayrollPreview(18000, $config, $ctx);
        $this->assertEquals(1800, $p['pf']);
        $this->assertEquals(1250, $p['employerPfEps']);
        $this->assertEquals(550, $p['employerPfEpf']);
        $this->assertEquals(135, $p['esi']);
        $this->assertEquals(585, $p['employerEsi']);
        $this->assertEquals(300, $p['professionalTax']);
        $this->assertEquals(0, $p['tds']);
        $this->assertEquals(2235, $p['totalDeductions']);
        $this->assertEquals(15765, $p['netSalary']);
        $this->assertTrue($p['statutory']['verifyWithCA']);
    }

    public function test_steady_state_tds_new_vs_old(): void
    {
        $config = C::defaultPayrollConfigJson();
        $base = ['rules' => Defaults::rules('2026-27'), 'year' => 2026, 'month' => 4, 'ptState' => 'MH'];
        $this->assertEquals(12567, C::calcPayrollPreview(150000, $config, $base + ['taxRegime' => 'NEW'])['tds']);
        $this->assertEquals(25288, C::calcPayrollPreview(150000, $config, $base + ['taxRegime' => 'OLD', 'declaredDeductions' => 150000])['tds']);
        $this->assertEquals(12567, C::calcEstimatedMonthlyTds(150000, $base + ['taxRegime' => 'NEW']));
    }

    public function test_preview_gross_plus_allowances_minus_deductions_is_net(): void
    {
        $config = C::defaultPayrollConfigJson();
        $config['allowances']['hra'] = 0.1;
        $config['allowances']['medical'] = 0.2;
        $config['allowances']['special'] = 1234.567;
        $config['allowances']['custom'] = [['name' => 'Phone', 'amount' => 0.1]];
        $config['deductions']['pf'] = ['enabled' => true, 'mode' => 'percent', 'value' => 12];
        $config['deductions']['professionalTax'] = ['enabled' => true, 'amount' => 200];
        $config['deductions']['esd'] = ['enabled' => true, 'amount' => 500, 'type' => 'monthly', 'totalAmount' => 6000, 'deductedToDate' => 1000];
        $config['deductions']['custom'] = [['name' => 'Canteen', 'amount' => 0.1], ['name' => 'Club', 'amount' => 0.2]];
        $p = C::calcPayrollPreview(self::BASIC, $config);

        $this->assertEquals(33333.33, $p['grossSalary']);
        $this->assertEquals(1234.97, $p['totalAllowances']);
        $this->assertEquals(0.3, $p['otherDeductions']);
        $this->assertEquals(500, $p['esd']);
        $this->assertEquals(4500, $p['esdRemainingBalance']);
        $this->assertEquals(1000, $p['esdDeductedToDate']);
        $this->assertEquals(200, $p['professionalTax']);
        $expectedDed = M::add($p['pf'], $p['esi'], $p['tds'], $p['esd'], $p['professionalTax'], $p['otherDeductions']);
        $this->assertTrue(M::money($p['totalDeductions'])->isEqualTo($expectedDed));
        $this->assertEquals(0, $p['tds']);
        $this->assertEquals(4700.3, $p['totalDeductions']);
        $this->assertTrue(M::money($p['netSalary'])->isEqualTo(M::sub(M::add($p['grossSalary'], $p['totalAllowances']), $p['totalDeductions'])));
        $this->assertEquals(29868, $p['netSalary']);
    }

    public function test_deductions_capped_at_gross(): void
    {
        $config = C::defaultPayrollConfigJson();
        $config['deductions']['custom'] = [['name' => 'Recovery', 'amount' => 50000]];
        $p = C::calcPayrollPreview(10000.01, $config);
        $this->assertEquals(10000.01, $p['totalDeductions']);
        $this->assertEquals(0, $p['netSalary']);
    }

    public function test_esd_one_time_and_custom_reach_target(): void
    {
        $custom = C::calcEsdForMonth(['enabled' => true, 'type' => 'custom', 'amount' => 333.33, 'totalAmount' => 1000, 'deductedToDate' => 666.66]);
        $this->assertEquals(333.33, $custom['amount']);
        $this->assertSame(0.01, $custom['remainingBalance']);
        $this->assertEquals(999.99, $custom['deductedToDate']);
        $last = C::calcEsdForMonth(['enabled' => true, 'type' => 'custom', 'amount' => 333.33, 'totalAmount' => 1000, 'deductedToDate' => 999.99]);
        $this->assertEquals(0.01, $last['amount']);
        $this->assertEquals(0, $last['remainingBalance']);
        $this->assertEquals(1000, $last['deductedToDate']);
        $this->assertEquals(2500.5, C::calcEsdForMonth(['enabled' => true, 'type' => 'one_time', 'amount' => 0, 'totalAmount' => 2500.5, 'deductedToDate' => 0])['amount']);
        $this->assertEquals(0, C::calcEsdForMonth(['enabled' => true, 'type' => 'one_time', 'amount' => 0, 'totalAmount' => 2500.5, 'deductedToDate' => 2500.5])['amount']);
    }

    public function test_emi_and_schedule_closes_at_zero(): void
    {
        $this->assertEquals(3333.33, C::calcEmi(10000, 0, 3));
        $this->assertEquals(8884.88, C::calcEmi(100000, 12, 12));
        $this->assertEquals(11594.01, C::calcEmi(250000, 10.5, 24));
        $this->assertEquals(0, C::calcEmi(1000, 0, 0));

        $schedule = C::buildEmiAmounts(10000, 3333.33, 3, 0);
        $this->assertSame(['3333.33', '3333.33', '3333.34'], array_map(fn ($d) => M::toFixed2($d), $schedule));
        $this->assertTrue(M::sum($schedule)->isEqualTo(10000));
        $withInterest = C::buildEmiAmounts(100000, 8884.88, 12, 12);
        $this->assertCount(12, $withInterest);
        foreach ($withInterest as $d) {
            $this->assertTrue($d->isEqualTo('8884.88'));
        }
    }

    public function test_payslip_totals_with_lop_loan_and_reimbursement(): void
    {
        $days = C::calendarDaysInMonth(2026, 1);
        $earnings = [
            ['code' => 'BASIC', 'amount' => self::BASIC],
            ['code' => 'HRA', 'amount' => 13333.33],
            ['code' => 'REIMB', 'amount' => M::toNumber(M::sum([0.1, 0.2, 1499.99]))],
        ];
        $deductions = [
            ['code' => 'LOP', 'amount' => C::calcProratedAmount(self::BASIC, 2.5, $days)],
            ['code' => 'TDS', 'amount' => 333.33],
            ['code' => 'LOAN_EMI', 'amount' => M::toNumber(M::sumBy([3333.33, 1250.005], fn ($e) => M::round2($e)))],
        ];
        $t = C::calcPayslipTotals($earnings, $deductions);
        $this->assertEquals(1500.29, $earnings[2]['amount']);
        $this->assertEquals(4583.34, $deductions[2]['amount']);
        $this->assertSame('48166.95', M::toFixed2($t['gross']));
        $this->assertSame('7604.84', M::toFixed2($t['totalDeductions']));
        $this->assertSame('40562.11', M::toFixed2($t['net']));
        $this->assertTrue($t['gross']->minus($t['totalDeductions'])->isEqualTo($t['net']));
    }

    public function test_month_net_payable_is_exact(): void
    {
        $daily = C::calcDailySalary(self::BASIC, 30);
        $net = C::calcMonthNetPayable([
            'grossMonthly' => self::BASIC,
            'absentDeduction' => M::toNumber(M::mul($daily, 2)),
            'normalHalfDayDeduction' => M::toNumber(M::div($daily, 2)),
            'lateConversionDeduction' => 0,
            'pf' => 1800, 'esd' => 500, 'tds' => 333.33, 'otherDeductions' => 0.1,
        ]);
        $this->assertEquals(27922.12, $net);
        $this->assertEquals(0, C::calcMonthNetPayable([
            'grossMonthly' => 100, 'absentDeduction' => 500, 'normalHalfDayDeduction' => 0, 'lateConversionDeduction' => 0,
            'pf' => 0, 'esd' => 0, 'tds' => 0, 'otherDeductions' => 0,
        ]));
    }
}
