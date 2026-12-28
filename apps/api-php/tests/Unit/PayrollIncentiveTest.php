<?php

namespace Tests\Unit;

use App\Services\Payroll\Incentive;
use PHPUnit\Framework\TestCase;

/** Port of apps/api/src/payroll/incentive.spec.ts */
class PayrollIncentiveTest extends TestCase
{
    private const RULES = ['enabled' => true, 'amount' => 500, 'maxLateMarks' => 0, 'requireNoHalfDay' => true, 'requireNoAbsent' => true, 'requireNoUlob' => true];

    private const CLEAN = ['lateMarks' => 0, 'absentDays' => 0, 'halfDays' => 0, 'ulobDays' => 0];

    public function test_eligibility_rules(): void
    {
        $r = self::RULES;
        $c = self::CLEAN;
        $this->assertTrue(Incentive::isEligible($c, $r));
        $this->assertFalse(Incentive::isEligible(['absentDays' => 2] + $c, $r));
        $this->assertFalse(Incentive::isEligible(['halfDays' => 1] + $c, $r));
        $this->assertFalse(Incentive::isEligible(['ulobDays' => 1] + $c, $r));
        $this->assertFalse(Incentive::isEligible(['lateMarks' => 1] + $c, $r));
        $this->assertTrue(Incentive::isEligible(['lateMarks' => 2] + $c, ['maxLateMarks' => 2] + $r));
        $this->assertTrue(Incentive::isEligible(['absentDays' => 1, 'halfDays' => 1] + $c, ['requireNoAbsent' => false, 'requireNoHalfDay' => false] + $r));
        $this->assertFalse(Incentive::isEligible($c, ['enabled' => false] + $r));
        $this->assertFalse(Incentive::isEligible($c, ['amount' => 0] + $r));
    }

    public function test_tally_counts_the_month(): void
    {
        $this->assertSame(['lateMarks' => 3, 'absentDays' => 1, 'halfDays' => 1, 'ulobDays' => 1], Incentive::tallyMonthAttendance([
            ['status' => 'P', 'isLate' => true],
            ['status' => 'L', 'isLate' => true],
            ['status' => 'A'],
            ['status' => 'HD', 'isLate' => true],
            ['status' => 'ULOB'],
            ['status' => 'WO'],
        ]));
    }
}
