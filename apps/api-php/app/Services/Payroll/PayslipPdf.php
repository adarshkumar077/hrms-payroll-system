<?php

namespace App\Services\Payroll;

use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * Payslip PDF (dompdf). Node has no PDF endpoint — the web app prints its payslip page
 * (apps/web/src/app/payroll/payslips/[id]/page.tsx). This renders the same content: header,
 * earnings, deductions, gross / total, salary breakdown (gross, ESD, PF, TDS), net, paid status.
 */
final class PayslipPdf
{
    private static function f(float|int $n): string
    {
        return number_format((float) $n, 2, '.', '');
    }

    private static function e(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }

    public static function html(array $v): string
    {
        $rows = function (array $items) {
            $out = '';
            foreach ($items as $i) {
                $out .= '<tr><td>'.self::e($i['name']).'</td><td class="r">'.self::f($i['amount']).'</td></tr>';
            }

            return $out;
        };
        $paid = $v['paidAt']
            ? 'Paid on '.CarbonImmutable::instance($v['paidAt'])->setTimezone(config('app.business_timezone', 'Asia/Kolkata'))->format('d/m/Y H:i')
            : 'Unpaid';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"/><style>'
            .'body{font-family:DejaVu Sans,sans-serif;font-size:11px;color:#0c1a16}'
            .'h1{color:#1a6b54;font-size:20px;margin:0}.meta{color:#666;margin:4px 0 16px}'
            .'table{width:100%;border-collapse:collapse}td{padding:3px 4px}.r{text-align:right}'
            .'.cols td.col{width:50%;vertical-align:top;padding:0 8px 0 0}.tot td{border-top:1px solid #999;font-weight:bold}'
            .'.box{margin-top:16px;padding:10px;border:1px solid #cfe5dc;background:#f3faf7}'
            .'.net{font-size:14px;color:#1a6b54;font-weight:bold;border-top:1px solid #999;padding-top:6px;margin-top:6px}'
            .'</style></head><body>'
            .'<h1>EITF Payslip</h1>'
            .'<p class="meta">'.self::e($v['period']).' · '.self::e($v['employeeCode']).' '.self::e($v['firstName']).'</p>'
            .'<table class="cols"><tr><td class="col"><b>Earnings</b><table>'.$rows($v['earnings'])
            .'<tr class="tot"><td>Gross</td><td class="r">'.self::f($v['gross']).'</td></tr></table></td>'
            .'<td class="col"><b>Deductions</b><table>'.$rows($v['deductions'])
            .'<tr class="tot"><td>Total</td><td class="r">'.self::f($v['totalDeductions']).'</td></tr></table></td></tr></table>'
            .'<div class="box"><b>Salary Breakdown</b><table>'
            .'<tr><td>Gross Salary</td><td class="r">'.self::f($v['gross']).'</td></tr>'
            .'<tr><td>Deposit (ESD)</td><td class="r">'.self::f($v['esd']).'</td></tr>'
            .'<tr><td>PF</td><td class="r">'.self::f($v['pf']).'</td></tr>'
            .'<tr><td>TDS</td><td class="r">'.self::f($v['tds']).'</td></tr></table>'
            .'<p class="net">Net Salary: '.self::f($v['net']).'</p></div>'
            .'<p>'.self::e($paid).'</p>'
            .'</body></html>';
    }

    public static function render(array $view): string
    {
        $opts = new Options;
        $opts->set('isRemoteEnabled', false);
        $opts->set('defaultFont', 'DejaVu Sans');
        $pdf = new Dompdf($opts);
        $pdf->loadHtml(self::html($view));
        $pdf->setPaper('A4');
        $pdf->render();

        return (string) $pdf->output();
    }
}
