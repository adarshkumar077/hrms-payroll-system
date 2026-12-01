<?php

namespace App\Services\Payroll\Exports;

use App\Exceptions\ApiException;
use App\Services\Payroll\Js;
use App\Support\Audit;
use App\Support\AuthUser;
use Illuminate\Support\Facades\DB;

/** Port of apps/api/src/payroll/exports/payroll-exports.service.ts. */
class PayrollExportsService
{
    private const EXPORTABLE = ['APPROVED', 'LOCKED'];

    /** payroll_lines + employee (+ government ids, bank) + run period, as raw rows. */
    private function lineQuery()
    {
        return DB::table('payroll_lines as l')
            ->join('payroll_runs as r', 'r.id', '=', 'l.payroll_run_id')
            ->join('employees as e', 'e.id', '=', 'l.employee_id')
            ->leftJoin('employee_government as g', 'g.employee_id', '=', 'e.id')
            ->leftJoin('employee_bank as b', 'b.employee_id', '=', 'e.id')
            ->select(
                'l.*', 'r.year', 'r.month',
                'e.employee_code', 'e.first_name', 'e.middle_name', 'e.last_name', 'e.display_name', 'e.tax_regime',
                'e.old_regime_declared_deductions',
                'g.pan_number', 'g.uan', 'g.esic_number', 'b.account_number', 'b.ifsc',
            );
    }

    private static function items(?string $json): array
    {
        $v = $json === null ? null : json_decode($json, true);
        if (! is_array($v) || ! array_is_list($v)) {
            return [];
        }

        return array_map(fn ($i) => [
            'code' => is_array($i) && isset($i['code']) ? (string) (is_bool($i['code']) ? ($i['code'] ? 'true' : 'false') : (is_scalar($i['code']) ? $i['code'] : '')) : '',
            'amount' => is_array($i) ? Js::number($i['amount'] ?? 0) : 0,
        ], $v);
    }

    /** toExportLine (Node). */
    public static function toExportLine(object $l): array
    {
        $display = trim((string) ($l->display_name ?? ''));
        $joined = trim(implode(' ', array_filter([$l->first_name, $l->middle_name, $l->last_name], fn ($x) => $x !== null && $x !== '')));
        $name = $display !== '' ? $display : ($joined !== '' ? $joined : $l->employee_code);

        return [
            'employeeCode' => $l->employee_code,
            'name' => $name,
            'uan' => $l->uan,
            'esicNumber' => $l->esic_number,
            'pan' => $l->pan_number,
            'bankAccount' => $l->account_number,
            'ifsc' => $l->ifsc,
            'regime' => $l->tax_regime,
            'declaredDeductions' => $l->old_regime_declared_deductions,
            'year' => (int) $l->year,
            'month' => (int) $l->month,
            'lopDays' => $l->lop_days + 0,
            'gross' => $l->gross_earnings,
            'net' => $l->net_pay,
            'earnings' => self::items($l->earnings_json),
            'deductions' => self::items($l->deductions_json),
            'employerPfEps' => $l->employer_pf_eps,
            'employerPfEpf' => $l->employer_pf_epf,
            'employerEsi' => $l->employer_esi,
            'statutory' => $l->statutory_json === null ? null : json_decode($l->statutory_json, true),
        ];
    }

    /** @return array{0:object,1:list<array>} */
    private function loadRun(string $companyId, string $id): array
    {
        $run = DB::table('payroll_runs')->where('id', $id)->where('company_id', $companyId)->first();
        if (! $run) {
            throw new ApiException(404, 'Payroll run not found');
        }
        if (! in_array($run->status, self::EXPORTABLE, true)) {
            throw new ApiException(400, 'Exports are available only for APPROVED or LOCKED payroll runs');
        }
        $lines = $this->lineQuery()->where('l.payroll_run_id', $run->id)->orderBy('e.employee_code')->get()
            ->map(fn ($l) => self::toExportLine($l))->all();

        return [$run, $lines];
    }

    private function record(AuthUser $user, ?string $entityId, string $kind, array $meta): void
    {
        Audit::log($user->companyId, 'OTHER', 'PayrollExport', $entityId, $user->id, ['kind' => $kind, ...$meta]);
    }

    private function tag(object $run): string
    {
        return sprintf('%d-%02d', $run->year, $run->month);
    }

    public function validation(AuthUser $user, string $id): array
    {
        [, $lines] = $this->loadRun($user->companyId, $id);

        return StatutoryExports::validateExportLines($lines);
    }

    /** @return array{filename:string,content:string,contentType:string,missingUan:int,skippedNoPf:int,included:int} */
    public function pfEcr(AuthUser $user, string $id): array
    {
        [$run, $lines] = $this->loadRun($user->companyId, $id);
        $ecr = StatutoryExports::buildEcrFile($lines);
        $this->record($user, $run->id, 'PF_ECR', ['period' => $this->tag($run), 'rows' => $ecr['included'], 'missingUan' => count($ecr['missingUan'])]);

        return [
            'filename' => 'pf_ecr_'.$this->tag($run).'.txt',
            'content' => $ecr['content'],
            'contentType' => 'text/plain; charset=utf-8',
            'missingUan' => count($ecr['missingUan']),
            'skippedNoPf' => $ecr['skippedNoPf'],
            'included' => $ecr['included'],
        ];
    }

    public function esiSheet(AuthUser $user, string $id): array
    {
        [$run, $lines] = $this->loadRun($user->companyId, $id);
        $rows = StatutoryExports::buildEsiRows($lines);
        $this->record($user, $run->id, 'ESI_SHEET', ['period' => $this->tag($run), 'rows' => count($rows)]);

        return ExportEngine::build('excel', 'ESI contribution '.$this->tag($run), $rows);
    }

    public function bankCsv(AuthUser $user, string $id): array
    {
        [$run, $lines] = $this->loadRun($user->companyId, $id);
        $rows = StatutoryExports::buildBankRows($lines, (int) $run->year, (int) $run->month);
        $this->record($user, $run->id, 'BANK_TRANSFER', ['period' => $this->tag($run), 'rows' => count($rows)]);

        return ExportEngine::build('csv', 'Bank transfer '.$this->tag($run), $rows);
    }

    public function tds(AuthUser $user, ?string $fy, string $format): array
    {
        $start = StatutoryExports::parseFinancialYear($fy);
        if ($start === null) {
            throw new ApiException(400, 'fy must look like 2026-27');
        }
        $months = StatutoryExports::fyMonths($start);
        $lines = $this->lineQuery()->where('l.company_id', $user->companyId)->whereIn('r.status', self::EXPORTABLE)
            ->where(function ($q) use ($months) {
                foreach ($months as $m) {
                    $q->orWhere(fn ($w) => $w->where('r.year', $m['year'])->where('r.month', $m['month']));
                }
            })->get()->map(fn ($l) => self::toExportLine($l))->all();
        $data = StatutoryExports::buildTdsRows($lines, $fy);
        $this->record($user, null, 'TDS_FORM16_DATA', ['fy' => $fy, 'rows' => count($data), 'note' => StatutoryExports::TDS_EXPORT_NOTE]);

        return ExportEngine::build($format, "TDS Form16 24Q data FY {$fy}", $data);
    }
}
