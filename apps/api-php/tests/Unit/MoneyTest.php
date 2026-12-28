<?php

namespace Tests\Unit;

use App\Support\Money as M;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/** Port of apps/api/src/common/money.spec.ts */
class MoneyTest extends TestCase
{
    private function eq(string $expected, BigDecimal $actual): void
    {
        $this->assertSame($expected, M::toPlain($actual));
    }

    public function test_point_one_plus_point_two_is_exactly_point_three(): void
    {
        $this->assertNotSame(0.3, 0.1 + 0.2); // the float bug this module exists to avoid
        $this->assertTrue(M::add(0.1, 0.2)->isEqualTo('0.3'));
        $this->assertSame(0.3, M::toNumber(M::add(0.1, 0.2)));
        $this->eq('0.3', M::add('0.1', '0.2'));
    }

    public function test_constructors_accept_number_string_decimal_and_treat_garbage_as_zero(): void
    {
        $this->eq('12.5', M::money(12.5));
        $this->eq('33333.33', M::money('33333.33'));
        $this->eq('1.23', M::money(BigDecimal::of('1.23')));
        foreach ([null, '', 'abc', NAN, INF, -INF] as $v) {
            $this->assertTrue(M::money($v)->isZero(), 'money('.var_export($v, true).')');
        }
    }

    public function test_round_half_up_at_point_zero_zero_five(): void
    {
        $this->assertSame('1.01', M::toFixed2('1.005'));
        $this->assertSame('2.68', M::toFixed2('2.675')); // round(2.675, 2) float trap
        $this->assertSame('1.00', M::toFixed2('1.004999'));
        $this->assertSame('-1.01', M::toFixed2('-1.005'));
        $this->assertSame(1.01, M::toNumber(1.005));
        $this->assertSame(0.13, M::toNumber('0.125'));
        $this->assertSame(0.14, M::toNumber('0.135'));
    }

    public function test_add_sub_mul_div_percent_of(): void
    {
        $this->eq('33.34', M::sub(100, 33.33, 33.33));
        $this->eq('59.97', M::mul('19.99', 3));
        $this->eq('33.33', M::round2(M::div(100, 3)));
        $this->assertTrue(M::div(100, 0)->isZero(), 'divide by zero -> 0');
        $this->eq('333.3333', M::percentOf(33333.33, 1));
        $this->eq('333.33', M::round2(M::percentOf(33333.33, 1)));
        $this->eq('1800', M::round2(M::percentOf('15000', 12)));
    }

    public function test_sum_and_sum_by_are_exact_over_many_paise_values(): void
    {
        $tenCents = array_fill(0, 10, 0.1);
        $this->assertNotSame(1.0, array_sum($tenCents));
        $this->eq('1', M::sum($tenCents));
        $this->eq('0.1', M::sumBy([['a' => 0.07], ['a' => 0.01], ['a' => 0.02]], fn ($r) => $r['a']));
    }

    public function test_min_max_non_negative(): void
    {
        $this->eq('2.5', M::max(1, '2.5', 2));
        $this->eq('0.5', M::min(1, '0.5', 2));
        $this->assertTrue(M::nonNegative(-5)->isZero());
        $this->eq('5', M::nonNegative(5));
    }

    public function test_to_number_or_null_to_db_to_fixed2(): void
    {
        $this->assertSame(1234.5, M::toNumber(BigDecimal::of('1234.5')));
        $this->assertSame(0.0, M::toNumber(BigDecimal::of('-0.001'))); // no -0
        $this->assertSame('0', (string) M::toNumber('-0.001')); // not "-0"
        $this->assertNull(M::toNumberOrNull(null));
        $this->assertSame(7.78, M::toNumberOrNull('7.777'));
        $this->assertSame('100.00', (string) M::toDb('99.999'));
        $this->assertNull(M::toDbOrNull(null));
        $this->assertNull(M::toDbOrNull(''));
        $this->assertSame('5.00', M::toFixed2(5));
    }

    public function test_serialize_money_converts_nested_decimals_and_leaves_the_rest(): void
    {
        $d = new \DateTimeImmutable('2026-01-01T00:00:00Z');
        $input = [
            'netPay' => BigDecimal::of('45000.5'),
            'paidAmount' => null,
            'lopDays' => 1.5,
            'name' => 'A',
            'when' => $d,
            'lines' => [['amount' => BigDecimal::of('0.125')], ['amount' => 3]],
            'nested' => ['deep' => ['balanceAfter' => BigDecimal::of('10')]],
        ];
        $out = M::serializeMoney($input);
        $this->assertSame([
            'netPay' => 45000.5,
            'paidAmount' => null,
            'lopDays' => 1.5,
            'name' => 'A',
            'when' => '2026-01-01T00:00:00.000Z',
            'lines' => [['amount' => 0.13], ['amount' => 3]],
            'nested' => ['deep' => ['balanceAfter' => 10]],
        ], $out);
        $this->assertSame('{"a":10,"b":0.13}', json_encode(M::serializeMoney(['a' => BigDecimal::of('10.00'), 'b' => BigDecimal::of('0.125')])));
        $this->assertInstanceOf(BigDecimal::class, $input['netPay']); // input not mutated
    }

    public function test_serialize_money_handles_shared_references(): void
    {
        $shared = ['amount' => BigDecimal::of('1.5')];
        $out = M::serializeMoney(['a' => $shared, 'b' => $shared, 'list' => [$shared]]);
        $this->assertSame(['a' => ['amount' => 1.5], 'b' => ['amount' => 1.5], 'list' => [['amount' => 1.5]]], $out);
    }
}
