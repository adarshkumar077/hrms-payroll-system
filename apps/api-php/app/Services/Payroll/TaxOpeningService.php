<?php

namespace App\Services\Payroll;

use App\Exceptions\ApiException;
use App\Models\EmployeeTaxOpeningBalance;
use App\Services\Payroll\Statutory\Common;
use App\Support\Audit;
use App\Support\AuthUser;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Port of apps/api/src/payroll/tax-opening/tax-opening.service.ts (mid-year go-live opening balances). */
class TaxOpeningService
{
    private const MAX = 100000000;

    /** Node amount(): '' / null → 0; strips , spaces ₹; 0..MAX → Math.round(n × 100) / 100; else null. */
    public static function amount(mixed $v): int|float|null
    {
        if ($v === null || $v === '') {
            return 0;
        }
        if (Js::isNumber($v)) {
            $n = $v;
        } elseif (is_string($v)) {
            $n = Js::number(preg_replace('/[,\s₹]/u', '', $v));
        } else {
            return null; // String(true) / String({}) → NaN
        }
        if (is_nan((float) $n) || ! is_finite((float) $n) || $n < 0 || $n > self::MAX) {
            return null;
        }

        return floor($n * 100 + 0.5) / 100; // JS Math.round (n ≥ 0)
    }

    private function assertFy(?string $fy): void
    {
        if (! preg_match('/^(20\d{2})-(\d{2})$/', $fy ?? '', $m) || ((int) $m[1] + 1) % 100 !== (int) $m[2]) {
            throw new ApiException(400, 'financialYear must look like 2026-27.');
        }
    }

    public function list(AuthUser $user, ?string $financialYear): array
    {
        $now = CarbonImmutable::now(config('app.business_timezone', 'Asia/Kolkata'));
        $fy = ($financialYear !== null && $financialYear !== '') ? $financialYear : Common::financialYearOf($now->year, $now->month);
        $this->assertFy($fy);
        $rows = EmployeeTaxOpeningBalance::query()
            ->join('employees as e', 'e.id', '=', 'employee_tax_opening_balances.employee_id')
            ->where('employee_tax_opening_balances.company_id', $user->companyId)
            ->where('employee_tax_opening_balances.financial_year', $fy)
            ->orderBy('e.employee_code')
            ->get(['employee_tax_opening_balances.*', 'e.employee_code', 'e.first_name', 'e.last_name']);

        return [
            'financialYear' => $fy,
            'rows' => $rows->map(fn ($r) => [
                'id' => $r->id,
                'employeeCode' => $r->employee_code,
                'name' => implode(' ', array_filter([$r->first_name, $r->last_name], fn ($x) => $x !== null && $x !== '')),
                'taxableGross' => Money::toNumber($r->taxable_gross),
                'tdsDeducted' => Money::toNumber($r->tds_deducted),
                'professionalTax' => Money::toNumber($r->professional_tax),
                'source' => $r->source,
                'updatedAt' => $r->updated_at,
            ])->all(),
        ];
    }

    /** All-or-nothing upsert by Employee ID; `dryRun` validates without saving. */
    public function save(AuthUser $user, mixed $body): array
    {
        $body = is_array($body) ? $body : [];
        $fy = trim(is_scalar($body['financialYear'] ?? null) ? (string) $body['financialYear'] : '');
        $this->assertFy($fy);
        $source = trim(is_scalar($body['source'] ?? null) ? (string) $body['source'] : '');
        if (mb_strlen($source) < 3) {
            throw new ApiException(400, 'Describe the source of the figures (e.g. "Apr–Nov 2026 old payroll, CA-verified").');
        }
        $input = (is_array($body['rows'] ?? null) && array_is_list($body['rows'])) ? $body['rows'] : [];
        if (! $input || count($input) > 5000) {
            throw new ApiException(400, 'Provide 1–5000 rows.');
        }
        $codes = array_map(fn ($r) => trim(is_array($r) && is_scalar($r['employeeCode'] ?? null) ? (string) $r['employeeCode'] : ''), $input);
        $byCode = DB::table('employees')->where('company_id', $user->companyId)
            ->whereIn('employee_code', array_values(array_filter($codes)))->pluck('id', 'employee_code')->all();

        $seen = [];
        $errors = [];
        $valid = [];
        foreach ($input as $i => $r) {
            $r = is_array($r) ? $r : [];
            $code = $codes[$i];
            $row = $i + 1;
            if ($code === '') {
                $errors[] = ['row' => $row, 'employeeCode' => '', 'message' => 'Employee ID is required'];

                continue;
            }
            if (isset($seen[$code])) {
                $errors[] = ['row' => $row, 'employeeCode' => $code, 'message' => 'duplicate Employee ID in this list'];

                continue;
            }
            $seen[$code] = true;
            $employeeId = $byCode[$code] ?? null;
            if (! $employeeId) {
                $errors[] = ['row' => $row, 'employeeCode' => $code, 'message' => 'no employee with this Employee ID'];

                continue;
            }
            $taxableGross = self::amount($r['taxableGross'] ?? null);
            $tdsDeducted = self::amount($r['tdsDeducted'] ?? null);
            $professionalTax = self::amount($r['professionalTax'] ?? null);
            $msg = match (true) {
                $taxableGross === null => 'taxable gross must be a non-negative amount',
                $tdsDeducted === null => 'TDS must be a non-negative amount',
                $professionalTax === null => 'professional tax must be a non-negative amount',
                $tdsDeducted > $taxableGross => 'TDS cannot exceed taxable gross',
                default => null,
            };
            if ($msg) {
                $errors[] = ['row' => $row, 'employeeCode' => $code, 'message' => $msg];

                continue;
            }
            $valid[] = compact('employeeId', 'taxableGross', 'tdsDeducted', 'professionalTax');
        }

        $fyStart = Common::financialYearStart($fy);
        $processedRuns = DB::table('payroll_runs')->where('company_id', $user->companyId)
            ->whereIn('status', ['APPROVED', 'LOCKED'])
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('year', $fyStart)->where('month', '>=', 4))
                ->orWhere(fn ($w) => $w->where('year', $fyStart + 1)->where('month', '<=', 3)))
            ->count();
        $summary = ['financialYear' => $fy, 'rows' => count($input), 'valid' => count($valid), 'errors' => count($errors), 'approvedRunsThisFy' => $processedRuns];
        if ($errors || Js::truthy($body['dryRun'] ?? null)) {
            return ['saved' => false, 'summary' => $summary, 'errors' => $errors];
        }

        $src = mb_substr($source, 0, 300);
        DB::transaction(function () use ($valid, $user, $fy, $src) {
            foreach ($valid as $v) {
                $existing = EmployeeTaxOpeningBalance::where('employee_id', $v['employeeId'])->where('financial_year', $fy)->first();
                $data = [
                    'source' => $src, 'entered_by' => $user->id,
                    'taxable_gross' => Money::toDb($v['taxableGross']),
                    'tds_deducted' => Money::toDb($v['tdsDeducted']),
                    'professional_tax' => Money::toDb($v['professionalTax']),
                ];
                if ($existing) {
                    $existing->fill($data)->save();
                } else {
                    EmployeeTaxOpeningBalance::create($data + [
                        'company_id' => $user->companyId, 'employee_id' => $v['employeeId'], 'financial_year' => $fy,
                    ]);
                }
            }
        });
        Audit::log($user->companyId, 'UPDATE', 'EmployeeTaxOpeningBalance', null, $user->id, [
            'event' => 'tax_opening_balances_saved', 'financialYear' => $fy, 'rows' => count($valid), 'source' => $src,
        ]);

        return ['saved' => true, 'summary' => $summary, 'errors' => []];
    }

    public function remove(AuthUser $user, string $id): array
    {
        $row = EmployeeTaxOpeningBalance::where('id', $id)->where('company_id', $user->companyId)->first();
        if (! $row) {
            throw new ApiException(400, 'Opening balance not found.');
        }
        $row->delete();
        Audit::log($user->companyId, 'DELETE', 'EmployeeTaxOpeningBalance', $id, $user->id, [
            'event' => 'tax_opening_balance_deleted', 'financialYear' => $row->financial_year,
        ]);

        return ['ok' => true];
    }
}
