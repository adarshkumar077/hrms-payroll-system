<?php

namespace App\Services\Payroll\Statutory;

/**
 * Port of parseStatutoryRules (apps/api/src/payroll/statutory/types.ts): validates a decoded JSON
 * value (assoc arrays) into the canonical rules array. Throws StatutoryRulesError.
 */
final class RulesParser
{
    private static function fail(string $path, string $msg): never
    {
        throw new StatutoryRulesError("Invalid statutory rules at {$path}: {$msg}");
    }

    private static function isObj(mixed $v): bool
    {
        // decoded JSON {} is [] (assoc decode), so an empty array counts as an empty object
        return is_array($v) && ($v === [] || ! array_is_list($v));
    }

    private static function obj(mixed $v, string $path): array
    {
        if (! self::isObj($v)) {
            self::fail($path, 'expected object');
        }

        return $v;
    }

    private static function num(mixed $v, string $path, ?float $min = null, ?float $max = null): int|float
    {
        if (! (is_int($v) || is_float($v)) || (is_float($v) && ! is_finite($v))) {
            self::fail($path, 'expected number');
        }
        if ($min !== null && $v < $min) {
            self::fail($path, 'must be ≥ '.self::fmt($min));
        }
        if ($max !== null && $v > $max) {
            self::fail($path, 'must be ≤ '.self::fmt($max));
        }

        return $v;
    }

    private static function fmt(float $n): string
    {
        return floor($n) == $n ? (string) (int) $n : (string) $n;
    }

    private static function bool(mixed $v, string $path): bool
    {
        if (! is_bool($v)) {
            self::fail($path, 'expected boolean');
        }

        return $v;
    }

    private static function str(mixed $v, string $path): string
    {
        if (! is_string($v)) {
            self::fail($path, 'expected string');
        }

        return $v;
    }

    private static function rounding(mixed $v, string $path): string
    {
        if ($v === 'PAISA' || $v === 'RUPEE' || $v === 'CEIL_RUPEE') {
            return $v;
        }
        self::fail($path, 'expected PAISA | RUPEE | CEIL_RUPEE');
    }

    private static function arr(mixed $v, string $path): array
    {
        if (! is_array($v) || ! array_is_list($v)) {
            self::fail($path, 'expected array');
        }

        return $v;
    }

    private static function upToSlabs(array $list, string $path): array
    {
        $prev = -INF;
        $n = count($list);
        foreach ($list as $i => $s) {
            $last = $i === $n - 1;
            if ($s['upTo'] === null) {
                if (! $last) {
                    self::fail("{$path}[{$i}].upTo", 'only the last slab may be open-ended');
                }

                continue;
            }
            if ($s['upTo'] <= $prev) {
                self::fail("{$path}[{$i}].upTo", 'slabs must be ascending');
            }
            $prev = $s['upTo'];
        }

        return $list;
    }

    private static function taxSlabs(mixed $v, string $path): array
    {
        $list = [];
        foreach (self::arr($v, $path) as $i => $raw) {
            $o = self::obj($raw, "{$path}[{$i}]");
            $list[] = [
                'upTo' => ($o['upTo'] ?? null) === null ? null : self::num($o['upTo'], "{$path}[{$i}].upTo", 0),
                'rate' => self::num($o['rate'] ?? null, "{$path}[{$i}].rate", 0, 100),
            ];
        }
        if (! $list) {
            self::fail($path, 'at least one slab required');
        }
        if ($list[count($list) - 1]['upTo'] !== null) {
            self::fail($path, 'last slab must be open-ended (upTo: null)');
        }

        return self::upToSlabs($list, $path);
    }

    private static function ptSlabs(mixed $v, string $path): array
    {
        $list = [];
        foreach (self::arr($v, $path) as $i => $raw) {
            $o = self::obj($raw, "{$path}[{$i}]");
            $slab = [
                'upTo' => ($o['upTo'] ?? null) === null ? null : self::num($o['upTo'], "{$path}[{$i}].upTo", 0),
                'amount' => self::num($o['amount'] ?? null, "{$path}[{$i}].amount", 0),
            ];
            if (($o['monthOverrides'] ?? null) !== null) {
                $mo = self::obj($o['monthOverrides'], "{$path}[{$i}].monthOverrides");
                $slab['monthOverrides'] = [];
                foreach ($mo as $k => $val) {
                    $k = (string) $k;
                    if (! preg_match('/^\d+$/', $k) || (int) $k < 1 || (int) $k > 12) {
                        self::fail("{$path}[{$i}].monthOverrides.{$k}", 'month must be 1–12');
                    }
                    $slab['monthOverrides'][$k] = self::num($val, "{$path}[{$i}].monthOverrides.{$k}", 0);
                }
            }
            $list[] = $slab;
        }
        if ($list && $list[count($list) - 1]['upTo'] !== null) {
            self::fail($path, 'last slab must be open-ended (upTo: null)');
        }

        return self::upToSlabs($list, $path);
    }

    private static function regime(mixed $v, string $path): array
    {
        $o = self::obj($v, $path);
        $r = self::obj($o['rebate87A'] ?? null, "{$path}.rebate87A");
        $surcharge = [];
        foreach (self::arr($o['surcharge'] ?? null, "{$path}.surcharge") as $i => $raw) {
            $s = self::obj($raw, "{$path}.surcharge[{$i}]");
            $surcharge[] = [
                'above' => self::num($s['above'] ?? null, "{$path}.surcharge[{$i}].above", 0),
                'rate' => self::num($s['rate'] ?? null, "{$path}.surcharge[{$i}].rate", 0, 100),
            ];
        }
        foreach ($surcharge as $i => $s) {
            if ($i > 0 && $s['above'] <= $surcharge[$i - 1]['above']) {
                self::fail("{$path}.surcharge[{$i}]", 'must be ascending');
            }
        }

        return [
            'slabs' => self::taxSlabs($o['slabs'] ?? null, "{$path}.slabs"),
            'standardDeduction' => self::num($o['standardDeduction'] ?? null, "{$path}.standardDeduction", 0),
            'rebate87A' => [
                'incomeLimit' => self::num($r['incomeLimit'] ?? null, "{$path}.rebate87A.incomeLimit", 0),
                'maxRebate' => self::num($r['maxRebate'] ?? null, "{$path}.rebate87A.maxRebate", 0),
                'marginalRelief' => self::bool($r['marginalRelief'] ?? null, "{$path}.rebate87A.marginalRelief"),
            ],
            'surcharge' => $surcharge,
            'allowsChapterVIADeductions' => self::bool($o['allowsChapterVIADeductions'] ?? null, "{$path}.allowsChapterVIADeductions"),
        ];
    }

    public static function parse(mixed $value): array
    {
        $o = self::obj($value, '$');
        $it = self::obj($o['incomeTax'] ?? null, '$.incomeTax');
        $regimes = self::obj($it['regimes'] ?? null, '$.incomeTax.regimes');
        $pf = self::obj($o['pf'] ?? null, '$.pf');
        $esi = self::obj($o['esi'] ?? null, '$.esi');
        $ptRaw = self::obj($o['professionalTax'] ?? null, '$.professionalTax');
        $professionalTax = [];
        foreach ($ptRaw as $code => $raw) {
            $p = self::obj($raw, "$.professionalTax.{$code}");
            $periodicity = ($p['periodicity'] ?? null) === 'HALF_YEARLY' ? 'HALF_YEARLY'
                : ((($p['periodicity'] ?? null) === 'MONTHLY') ? 'MONTHLY' : null);
            if (! $periodicity) {
                self::fail("$.professionalTax.{$code}.periodicity", 'expected MONTHLY | HALF_YEARLY');
            }
            $state = [
                'name' => self::str($p['name'] ?? null, "$.professionalTax.{$code}.name"),
                'periodicity' => $periodicity,
                'slabs' => self::ptSlabs($p['slabs'] ?? null, "$.professionalTax.{$code}.slabs"),
            ];
            if (($p['femaleSlabs'] ?? null) !== null) {
                $state['femaleSlabs'] = self::ptSlabs($p['femaleSlabs'], "$.professionalTax.{$code}.femaleSlabs");
            }
            if (is_string($p['notes'] ?? null)) {
                $state['notes'] = $p['notes'];
            }
            $professionalTax[(string) $code] = $state;
        }
        $fy = self::str($o['financialYear'] ?? null, '$.financialYear');
        if (! preg_match('/^\d{4}-\d{2}$/', $fy)) {
            self::fail('$.financialYear', 'expected e.g. "2026-27"');
        }
        $out = [
            'financialYear' => $fy,
            'verifyWithCA' => self::bool($o['verifyWithCA'] ?? null, '$.verifyWithCA'),
            'incomeTax' => [
                'regimes' => [
                    'NEW' => self::regime($regimes['NEW'] ?? null, '$.incomeTax.regimes.NEW'),
                    'OLD' => self::regime($regimes['OLD'] ?? null, '$.incomeTax.regimes.OLD'),
                ],
                'cessPercent' => self::num($it['cessPercent'] ?? null, '$.incomeTax.cessPercent', 0, 100),
                'surchargeMarginalRelief' => self::bool($it['surchargeMarginalRelief'] ?? null, '$.incomeTax.surchargeMarginalRelief'),
                'monthlyTdsRounding' => self::rounding($it['monthlyTdsRounding'] ?? null, '$.incomeTax.monthlyTdsRounding'),
            ],
            'pf' => [
                'wageCeiling' => self::num($pf['wageCeiling'] ?? null, '$.pf.wageCeiling', 0),
                'restrictToWageCeiling' => self::bool($pf['restrictToWageCeiling'] ?? null, '$.pf.restrictToWageCeiling'),
                'employeePercent' => self::num($pf['employeePercent'] ?? null, '$.pf.employeePercent', 0, 100),
                'employerPercent' => self::num($pf['employerPercent'] ?? null, '$.pf.employerPercent', 0, 100),
                'epsPercent' => self::num($pf['epsPercent'] ?? null, '$.pf.epsPercent', 0, 100),
                'epsWageCeiling' => self::num($pf['epsWageCeiling'] ?? null, '$.pf.epsWageCeiling', 0),
                'rounding' => self::rounding($pf['rounding'] ?? null, '$.pf.rounding'),
            ],
            'esi' => [
                'grossThreshold' => self::num($esi['grossThreshold'] ?? null, '$.esi.grossThreshold', 0),
                'employeePercent' => self::num($esi['employeePercent'] ?? null, '$.esi.employeePercent', 0, 100),
                'employerPercent' => self::num($esi['employerPercent'] ?? null, '$.esi.employerPercent', 0, 100),
                'contributionPeriods' => self::bool($esi['contributionPeriods'] ?? null, '$.esi.contributionPeriods'),
                'rounding' => self::rounding($esi['rounding'] ?? null, '$.esi.rounding'),
            ],
            'professionalTax' => $professionalTax,
        ];
        if (is_array($o['notes'] ?? null) && array_is_list($o['notes'])) {
            $out['notes'] = array_values(array_filter($o['notes'], 'is_string'));
        }

        return $out;
    }
}
