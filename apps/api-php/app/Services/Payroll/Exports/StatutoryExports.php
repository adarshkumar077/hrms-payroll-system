<?php

namespace App\Services\Payroll\Exports;

use App\Services\Payroll\Js;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Port of apps/api/src/payroll/exports/statutory-exports.ts: pure builders for the EPFO ECR,
 * ESI sheet, bank transfer and TDS (Form 16 / 24Q data) exports. An "export line" is an array:
 * employeeCode, name, uan, esicNumber, pan, bankAccount, ifsc, regime, declaredDeductions, year,
 * month, lopDays, gross, net, earnings[], deductions[], employerPfEps, employerPfEpf, employerEsi, statutory.
 */
final class StatutoryExports
{
    public const ECR_SEPARATOR = '#~#';

    public const DEFAULT_EPS_WAGE_CEILING = 15000;

    public const TDS_EXPORT_NOTE = 'Data for Form 16 / 24Q preparation only - not the official form. Verify with your CA.';

    private const MONTH_LABEL = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    private static function m(mixed $v): BigDecimal
    {
        return Money::money(Js::m($v));
    }

    private static function itemSum(array $items, string $code): BigDecimal
    {
        return Money::sumBy(array_filter($items, fn ($i) => $i['code'] === $code), fn ($i) => Js::m($i['amount']));
    }

    private static function rupees(mixed $v): string
    {
        return (string) self::m($v)->toScale(0, RoundingMode::HalfUp);
    }

    private static function st(array $l, string ...$path): mixed
    {
        $v = $l['statutory'] ?? null;
        foreach ($path as $p) {
            if (! is_array($v) || ! array_key_exists($p, $v)) {
                return null;
            }
            $v = $v[$p];
        }

        return $v;
    }

    public static function pfEmployee(array $l): BigDecimal
    {
        $v = self::st($l, 'pf', 'employee');

        return $v !== null ? self::m($v) : self::itemSum($l['deductions'], 'PF');
    }

    public static function hasPf(array $l): bool
    {
        return self::pfEmployee($l)->isGreaterThan(0) || self::m($l['employerPfEpf'])->isGreaterThan(0) || self::m($l['employerPfEps'])->isGreaterThan(0);
    }

    public static function esiEmployee(array $l): BigDecimal
    {
        $v = self::st($l, 'esi', 'employee');

        return $v !== null ? self::m($v) : self::itemSum($l['deductions'], 'ESI');
    }

    public static function hasEsi(array $l): bool
    {
        return self::st($l, 'esi', 'applicable') === true || self::esiEmployee($l)->isGreaterThan(0) || self::m($l['employerEsi'])->isGreaterThan(0);
    }

    public static function tdsOf(array $l): BigDecimal
    {
        return self::itemSum($l['deductions'], 'TDS');
    }

    private static function ecrName(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/[#~\r\n]/', ' ', $s)));
    }

    private static function blank(?string $s): bool
    {
        return $s === null || trim($s) === '';
    }

    /** One ECR 2.0 line: 11 fields joined by #~#, whole rupees. */
    public static function buildEcrLine(array $l, int|float $epsWageCeiling = self::DEFAULT_EPS_WAGE_CEILING): string
    {
        $epfWage = self::m(self::st($l, 'pf', 'pfWage') ?? self::st($l, 'pf', 'actualWage') ?? 0);
        $epsWage = Money::min($epfWage, $epsWageCeiling);
        $gross = self::st($l, 'monthlyGross') ?? $l['gross'];
        $lop = Js::number($l['lopDays'] ?? 0);

        return implode(self::ECR_SEPARATOR, [
            trim($l['uan'] ?? ''),
            self::ecrName($l['name']),
            self::rupees($gross),
            self::rupees($epfWage),
            self::rupees($epsWage),
            self::rupees($epsWage),
            self::rupees(self::pfEmployee($l)),
            self::rupees($l['employerPfEps']),
            self::rupees($l['employerPfEpf']),
            (string) max(0, (int) floor($lop + 0.5)),
            '0',
        ]);
    }

    /** @return array{content:string,included:int,missingUan:list<array>,skippedNoPf:int} */
    public static function buildEcrFile(array $lines, int|float $epsWageCeiling = self::DEFAULT_EPS_WAGE_CEILING): array
    {
        $missing = [];
        $out = [];
        $skipped = 0;
        foreach ($lines as $l) {
            if (! self::hasPf($l)) {
                $skipped++;

                continue;
            }
            if (self::blank($l['uan'] ?? null)) {
                $missing[] = $l;

                continue;
            }
            $out[] = self::buildEcrLine($l, $epsWageCeiling);
        }

        return [
            'content' => $out ? implode("\r\n", $out)."\r\n" : '',
            'included' => count($out),
            'missingUan' => $missing,
            'skippedNoPf' => $skipped,
        ];
    }

    public static function daysInMonth(int $year, int $month): int
    {
        return cal_days_in_month(CAL_GREGORIAN, $month, $year);
    }

    public static function buildEsiRows(array $lines): array
    {
        $rows = [];
        foreach ($lines as $l) {
            if (! self::hasEsi($l)) {
                continue;
            }
            $rows[] = [
                'IP Number' => $l['esicNumber'] ?? '',
                'IP Name' => $l['name'],
                'No. of Days for which wages paid' => max(0, self::daysInMonth($l['year'], $l['month']) - ($l['lopDays'] ?? 0)),
                'Total Monthly Wages' => Money::toNumber(Money::round2(Js::m(self::st($l, 'monthlyGross') ?? $l['gross']))),
                'Reason Code for Zero Working Days' => '',
                'Last Working Day' => '',
                'Employee Contribution (ref)' => Money::toNumber(Money::round2(self::esiEmployee($l))),
                'Employer Contribution (ref)' => Money::toNumber(Money::round2(Js::m(self::st($l, 'esi', 'employer') ?? $l['employerEsi']))),
            ];
        }

        return $rows;
    }

    public static function buildBankRows(array $lines, int $year, int $month): array
    {
        $narration = sprintf('Salary %02d-%d', $month, $year);
        $rows = [];
        foreach ($lines as $l) {
            if (self::blank($l['bankAccount'] ?? null) || self::blank($l['ifsc'] ?? null) || ! self::m($l['net'])->isGreaterThan(0)) {
                continue;
            }
            $rows[] = [
                'Employee Name' => $l['name'],
                'Account Number' => trim($l['bankAccount']),
                'IFSC' => strtoupper(trim($l['ifsc'])),
                'Net Amount' => (string) Money::round2(Js::m($l['net'])),
                'Narration' => $narration,
            ];
        }

        return $rows;
    }

    /** @return array{missingUan:list<array>,missingEsicNumber:list<array>,missingPan:list<array>,missingBank:list<array>} */
    public static function validateExportLines(array $lines): array
    {
        $ref = fn ($l) => ['employeeCode' => $l['employeeCode'], 'name' => $l['name']];
        $pick = fn (callable $f) => array_values(array_map($ref, array_filter($lines, $f)));

        return [
            'missingUan' => $pick(fn ($l) => self::hasPf($l) && self::blank($l['uan'] ?? null)),
            'missingEsicNumber' => $pick(fn ($l) => self::hasEsi($l) && self::blank($l['esicNumber'] ?? null)),
            'missingPan' => $pick(fn ($l) => self::tdsOf($l)->isGreaterThan(0) && self::blank($l['pan'] ?? null)),
            'missingBank' => $pick(fn ($l) => self::m($l['net'])->isGreaterThan(0) && (self::blank($l['bankAccount'] ?? null) || self::blank($l['ifsc'] ?? null))),
        ];
    }

    public static function parseFinancialYear(?string $fy): ?int
    {
        if (! preg_match('/^(\d{4})-(\d{2})$/', $fy ?? '', $m)) {
            return null;
        }
        $start = (int) $m[1];

        return ($start + 1) % 100 === (int) $m[2] ? $start : null;
    }

    /** @return list<array{year:int,month:int}> */
    public static function fyMonths(int $startYear): array
    {
        return array_map(fn ($m) => ['year' => $m >= 4 ? $startYear : $startYear + 1, 'month' => $m], [4, 5, 6, 7, 8, 9, 10, 11, 12, 1, 2, 3]);
    }

    private static function taxableOf(array $l): BigDecimal
    {
        $mg = self::st($l, 'monthlyGross');
        if ($mg !== null) {
            return self::m($mg);
        }

        return Money::nonNegative(Money::sub(Js::m($l['gross']), self::itemSum($l['earnings'], 'REIMB')));
    }

    /** One row per employee with month-wise taxable gross and TDS (April..March) plus totals. */
    public static function buildTdsRows(array $lines, string $fy): array
    {
        $start = self::parseFinancialYear($fy);
        if ($start === null) {
            throw new \InvalidArgumentException('Invalid financial year');
        }
        $months = self::fyMonths($start);
        $byEmp = [];
        foreach ($lines as $l) {
            $in = false;
            foreach ($months as $m) {
                if ($m['year'] === $l['year'] && $m['month'] === $l['month']) {
                    $in = true;
                }
            }
            if ($in) {
                $byEmp[$l['employeeCode']][] = $l;
            }
        }
        $codes = array_map('strval', array_keys($byEmp));
        sort($codes, SORT_STRING);
        $rows = [];
        foreach ($codes as $code) {
            $emp = $byEmp[$code];
            $sorted = $emp;
            usort($sorted, fn ($a, $b) => ($a['year'] * 100 + $a['month']) <=> ($b['year'] * 100 + $b['month']));
            $latest = end($sorted);
            $regime = $latest['regime'] ?? self::st($latest, 'taxRegime') ?? '';
            $row = [
                'Financial Year' => $fy,
                'Employee Code' => $code,
                'Employee Name' => $latest['name'],
                'PAN' => $latest['pan'] ?? '',
                'Tax Regime' => $regime,
                'Declared Old-Regime Deductions' => $regime === 'OLD' ? Money::toNumber(Money::round2(Js::m($latest['declaredDeductions'] ?? null))) : '',
            ];
            $totalTaxable = BigDecimal::zero();
            $totalTds = BigDecimal::zero();
            foreach ($months as $m) {
                $forMonth = array_filter($emp, fn ($l) => $l['year'] === $m['year'] && $l['month'] === $m['month']);
                $taxable = Money::sumBy($forMonth, fn ($l) => self::taxableOf($l));
                $tds = Money::sumBy($forMonth, fn ($l) => self::tdsOf($l));
                $label = self::MONTH_LABEL[$m['month'] - 1].'-'.$m['year'];
                $row["{$label} Taxable Gross"] = $forMonth ? Money::toNumber(Money::round2($taxable)) : '';
                $row["{$label} TDS"] = $forMonth ? Money::toNumber(Money::round2($tds)) : '';
                $totalTaxable = Money::add($totalTaxable, $taxable);
                $totalTds = Money::add($totalTds, $tds);
            }
            $row['Total Taxable Gross'] = Money::toNumber(Money::round2($totalTaxable));
            $row['Total TDS'] = Money::toNumber(Money::round2($totalTds));
            $row['Note'] = self::TDS_EXPORT_NOTE;
            $rows[] = $row;
        }

        return $rows;
    }
}
