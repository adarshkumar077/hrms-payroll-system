<?php

namespace App\Services\Attendance;

use App\Support\Money;
use Brick\Math\BigDecimal;

/**
 * The two payroll-calculator helpers the attendance module needs (calcDailySalary and
 * calcDailyEarning in apps/api/src/payroll/payroll-calculator.ts), kept local so attendance does
 * not depend on the payroll port. Same maths: gross ÷ calendar days, HALF_UP to 2dp.
 */
final class DailyPay
{
    public static function dailySalary(BigDecimal|int|float|string|null $grossMonthly, int $calendarDays = 30): float
    {
        if ($calendarDays <= 0) {
            return 0.0;
        }

        return Money::toNumber(Money::div($grossMonthly, $calendarDays));
    }

    /** @return array{amount: float, label: string} */
    public static function dailyEarning(string $status, int|float|string|null $dailySalary, array $opts = []): array
    {
        $d = Money::round2($dailySalary);
        $amt = fn ($v) => Money::toNumber($v);
        switch ($status) {
            case 'P':
            case 'WFH':
            case 'OD':
                return ['amount' => $amt($d), 'label' => 'Present'];
            case 'A':
            case 'ULOB':
                return ['amount' => $amt($d->negated()), 'label' => 'Absent'];
            case 'HD':
                return ['amount' => $amt(Money::div($d, 2)), 'label' => 'Half Day'];
            case 'PL':
                return ['amount' => $amt($d), 'label' => 'Paid Leave'];
            case 'H':
            case 'PH':
                return [
                    'amount' => ($opts['holidayPaid'] ?? true) !== false ? $amt($d) : 0.0,
                    'label' => $status === 'PH' ? 'Paid Holiday' : 'Holiday',
                ];
            case 'WO':
                if (! empty($opts['workedOnWeekOff'])) {
                    return ['amount' => $amt(Money::mul($d, 2)), 'label' => 'Week Off (Worked)'];
                }

                return ['amount' => $amt($d), 'label' => 'Week Off'];
            case 'L':
                return ['amount' => $amt($d), 'label' => 'Late'];
            default:
                return ['amount' => 0.0, 'label' => $status];
        }
    }
}
