<?php

namespace App\Services\Reports;

use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as XlDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Renders an AttendanceReports report as .xlsx (PhpSpreadsheet) or PDF (dompdf, DejaVu Sans so ₹ prints).
 * Null values print "—", never 0. Totals rows use SUM formulas in Excel.
 */
final class ReportDocument
{
    private const DARK = '1A6B54';

    public static function filename(array $r, string $ext): string
    {
        $p = $r['period'];
        $suffix = $p['month'] ? sprintf('%04d-%02d', $p['year'], $p['month']) : (string) $p['year'];
        if (($p['from'] ?? null) && ($p['to'] ?? null) && ! in_array($r['kind'], ['annual', 'holidays', 'monthly', 'payroll', 'deductions', 'salary-slip', 'complete-payroll'], true)) {
            $suffix = $p['from'] === $p['to'] ? $p['from'] : $p['from'].'_'.$p['to'];
        }
        if ($r['kind'] === 'salary-slip' || $r['kind'] === 'employee') {
            $code = $r['slip']['employee']['code'] ?? ($r['meta']['employee']['code'] ?? 'employee');
            $suffix = preg_replace('/[^\w.-]+/', '_', (string) $code).'-'.$suffix;
        }

        return "attendance-{$r['kind']}-{$suffix}.{$ext}";
    }

    // ── Excel ─────────────────────────────────────────────────────────────────────────

    public static function excel(array $r): string
    {
        $book = new Spreadsheet;
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $ws = $book->getActiveSheet();
        $ws->setTitle(mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', '', ucwords(str_replace('-', ' ', $r['kind']))), 0, 31));
        $cols = $r['columns'];
        $n = max(1, count($cols));
        $lastCol = Coordinate::stringFromColumnIndex($n);

        $put = fn (string $a, ?string $v) => $v === null ? null : $ws->setCellValueExplicit($a, $v, DataType::TYPE_STRING);
        $put('A1', $r['company']);
        $put('A2', $r['title']);
        $put('A3', 'Period: '.$r['period']['label'].' · Generated '.$r['generatedAt'].' · "—" = not available');
        foreach ([1, 2, 3] as $i) {
            $ws->mergeCells("A{$i}:{$lastCol}{$i}");
        }
        $ws->getStyle('A1')->getFont()->setBold(true)->setSize(15)->getColor()->setRGB(self::DARK);
        $ws->getStyle('A2')->getFont()->setBold(true)->setSize(12);
        $ws->getStyle('A3')->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('666666');

        $h = 5;
        foreach ($cols as $i => $c) {
            $put(Coordinate::stringFromColumnIndex($i + 1).$h, $c['label']);
            $ws->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth(match ($c['type']) {
                'money' => 15, 'number' => 11, 'date' => 13, default => in_array($c['key'], ['name', 'dayOff', 'reason', 'otherItems', 'statusLabel', 'outTime'], true) ? 26 : 14,
            });
        }
        $hs = $ws->getStyle("A{$h}:{$lastCol}{$h}");
        $hs->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $hs->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::DARK);
        $hs->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);

        $row = $h;
        foreach ($r['rows'] as $data) {
            $row++;
            foreach ($cols as $i => $c) {
                $a = Coordinate::stringFromColumnIndex($i + 1).$row;
                $v = $data[$c['key']] ?? null;
                if ($v === null || $v === '') {
                    $put($a, in_array($c['type'], ['money', 'number'], true) ? ReportFormat::DASH : null);
                    $ws->getStyle($a)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                } elseif ($c['type'] === 'money' || $c['type'] === 'number') {
                    $ws->setCellValue($a, (float) $v);
                } elseif ($c['type'] === 'date') {
                    $ws->setCellValue($a, XlDate::PHPToExcel(CarbonImmutable::parse((string) $v, 'UTC')));
                    $ws->getStyle($a)->getNumberFormat()->setFormatCode('dd-mmm-yyyy');
                } else {
                    $put($a, is_bool($v) ? ($v ? 'Yes' : 'No') : (string) $v);
                }
            }
        }
        $first = $h + 1;
        if ($r['totals'] !== null && $r['rows'] !== []) {
            $row++;
            $put("A{$row}", 'TOTAL');
            foreach ($cols as $i => $c) {
                if (! array_key_exists($c['key'], $r['totals'])) {
                    continue;
                }
                $L = Coordinate::stringFromColumnIndex($i + 1);
                $r['totals'][$c['key']] === null
                    ? $put("{$L}{$row}", ReportFormat::DASH)
                    : $ws->setCellValue("{$L}{$row}", "=SUM({$L}{$first}:{$L}".($row - 1).')');
            }
            $ts = $ws->getStyle("A{$row}:{$lastCol}{$row}");
            $ts->getFont()->setBold(true);
            $ts->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E8F3EF');
        }
        foreach ($cols as $i => $c) {
            $L = Coordinate::stringFromColumnIndex($i + 1);
            if ($c['type'] === 'money') {
                $ws->getStyle("{$L}{$first}:{$L}".max($row, $first))->getNumberFormat()->setFormatCode(MonthlyWorkbook::MONEY);
            }
        }
        if ($row >= $h) {
            $ws->getStyle("A{$h}:{$lastCol}{$row}")->getBorders()->getAllBorders()->setBorderStyle('thin')->getColor()->setRGB('B7C9C2');
        }
        if ($r['rows'] === []) {
            $put('A'.($row + 1), 'No data for this period.');
            $row++;
        }
        foreach ($r['notes'] as $note) {
            $row += 2;
            $put("A{$row}", $note);
            $ws->getStyle("A{$row}")->getFont()->setItalic(true);
        }

        $ws->freezePane('A'.($h + 1));
        $ws->getPageSetup()->setOrientation($n > 7 ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(1, $h);
        $ws->setShowGridlines(false);
        $ws->setPrintGridlines(false);

        $tmp = tempnam(sys_get_temp_dir(), 'rp');
        (new Xlsx($book))->save($tmp);
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        $book->disconnectWorksheets();
        unset($book, $ws);
        gc_collect_cycles();

        return $bytes;
    }

    // ── PDF ───────────────────────────────────────────────────────────────────────────

    private static function e(mixed $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }

    public static function money(int|float|null $v): string
    {
        return $v === null ? ReportFormat::DASH : '₹'.number_format((float) $v, 2);
    }

    private static function cell(array $c, mixed $v): string
    {
        if ($v === null || $v === '') {
            return in_array($c['type'], ['money', 'number'], true) ? ReportFormat::DASH : '';
        }

        return match ($c['type']) {
            'money' => self::money((float) $v),
            'number' => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.'),
            'date' => CarbonImmutable::parse((string) $v)->format('d M Y'),
            default => is_bool($v) ? ($v ? 'Yes' : 'No') : (string) $v,
        };
    }

    private static function css(): string
    {
        return '@page{margin:28px 26px 34px 26px}'
            .'body{font-family:"DejaVu Sans",sans-serif;font-size:8.5px;color:#14211d}'
            .'.co{font-size:15px;font-weight:bold;color:#1a6b54}.ttl{font-size:12px;font-weight:bold;margin:2px 0}'
            .'.meta{color:#666;font-size:8px;margin-bottom:8px}'
            .'table{width:100%;border-collapse:collapse}th{background:#1a6b54;color:#fff;text-align:left;padding:4px 3px;font-size:8px}'
            .'td{border-bottom:1px solid #dde7e3;padding:3px}td.r,th.r{text-align:right}tr.tot td{font-weight:bold;background:#e8f3ef;border-top:1px solid #1a6b54}'
            .'.note{margin-top:8px;color:#444;font-style:italic}.prov{color:#b42318;font-weight:bold;font-size:12px;border:2px solid #b42318;padding:4px;text-align:center;margin:6px 0}'
            .'h3{font-size:10px;margin:10px 0 4px;color:#1a6b54}.box td{border:1px solid #cfe5dc}.net td{font-size:11px;font-weight:bold;color:#1a6b54}'
            .'.pb{page-break-after:always}';
    }

    private static function head(array $r): string
    {
        return '<div class="co">'.self::e($r['company']).'</div><div class="ttl">'.self::e($r['title']).'</div>'
            .'<div class="meta">Period: '.self::e($r['period']['label']).' · Generated '.self::e($r['generatedAt']).'</div>';
    }

    private static function render(string $html, string $orientation): string
    {
        $o = new Options;
        $o->set('defaultFont', 'DejaVu Sans');
        $o->set('isRemoteEnabled', false);
        $pdf = new Dompdf($o);
        $pdf->loadHtml('<!DOCTYPE html><html><head><meta charset="utf-8"/><style>'.self::css().'</style></head><body>'.$html.'</body></html>', 'UTF-8');
        $pdf->setPaper('A4', $orientation);
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $canvas->page_text($canvas->get_width() - 90, $canvas->get_height() - 22, 'Page {PAGE_NUM} of {PAGE_COUNT}', null, 7, [0.4, 0.4, 0.4]);

        return (string) $pdf->output();
    }

    public static function pdf(array $r): string
    {
        if ($r['kind'] === 'salary-slip') {
            return self::slipPdf($r);
        }

        return self::render(self::head($r).self::table($r), count($r['columns']) > 7 ? 'landscape' : 'portrait');
    }

    private static function table(array $r): string
    {
        $cols = $r['columns'];
        $isNum = fn ($c) => in_array($c['type'], ['money', 'number'], true);
        $h = '<table><thead><tr>';
        foreach ($cols as $c) {
            $h .= '<th'.($isNum($c) ? ' class="r"' : '').'>'.self::e($c['label']).'</th>';
        }
        $h .= '</tr></thead><tbody>';
        foreach ($r['rows'] as $row) {
            $h .= '<tr>';
            foreach ($cols as $c) {
                $h .= '<td'.($isNum($c) ? ' class="r"' : '').'>'.self::e(self::cell($c, $row[$c['key']] ?? null)).'</td>';
            }
            $h .= '</tr>';
        }
        if ($r['rows'] === []) {
            $h .= '<tr><td colspan="'.count($cols).'">No data for this period.</td></tr>';
        } elseif ($r['totals'] !== null) {
            $h .= '<tr class="tot">';
            foreach ($cols as $i => $c) {
                $v = match (true) {
                    array_key_exists($c['key'], $r['totals']) => self::e(self::cell($c, $r['totals'][$c['key']])),
                    $i === 0 => 'TOTAL',
                    default => '',
                };
                $h .='<td'.($isNum($c) ? ' class="r"' : '').'>'.$v.'</td>';
            }
            $h .= '</tr>';
        }
        $h .= '</tbody></table>';
        foreach ($r['notes'] as $n) {
            $h .= '<div class="note">'.self::e($n).'</div>';
        }

        return $h;
    }

    private static function slipPdf(array $r): string
    {
        $s = $r['slip'];
        $e = $s['employee'];
        $c = $s['counts'];
        $h = self::head($r);
        if ($s['provisional']) {
            $h .= '<div class="prov">PROVISIONAL — payroll not yet generated for this month. Figures may change.</div>';
        } else {
            $h .= '<div class="meta">Payroll run status: '.self::e($s['runStatus']).($s['paidAt'] ? ' · Paid' : '').'</div>';
        }
        $kv = fn ($k, $v) => '<td><b>'.self::e($k).'</b></td><td>'.self::e($v ?? ReportFormat::DASH).'</td>';
        $h .= '<table class="box"><tr>'.$kv('Employee', $e['name']).$kv('Employee ID', $e['code']).'</tr>'
            .'<tr>'.$kv('Department', $e['department']).$kv('Designation', $e['designation']).'</tr>'
            .'<tr>'.$kv('Monthly gross', self::money($s['grossMonthly'])).$kv('Per-day salary', self::money($s['dailySalary'])).'</tr>'
            .'<tr>'.$kv('Calendar days', $s['calendarDays']).$kv('Paid days', $s['paidDays']).'</tr>'
            .'<tr>'.$kv('Present / Late', $c['present'].' / '.$c['late']).$kv('Half days (late-mark)', $c['halfDays'].' ('.$c['lateHalfDays'].')').'</tr>'
            .'<tr>'.$kv('Absent / ULOB', $c['absent'].' / '.$c['ulob']).$kv('Paid leave', $c['paidLeave']).'</tr></table>';

        $list = function (array $items, string $totalLabel, int|float|null $total) {
            $o = '<table>';
            foreach ($items as $i) {
                $o .= '<tr><td>'.self::e($i['name']).'</td><td class="r">'.self::money($i['amount']).'</td></tr>';
            }
            if ($items === []) {
                $o .= '<tr><td colspan="2">'.ReportFormat::DASH.'</td></tr>';
            }

            return $o.'<tr class="tot"><td>'.self::e($totalLabel).'</td><td class="r">'.self::money($total).'</td></tr></table>';
        };
        $h .= '<table><tr><td style="width:50%;vertical-align:top;border:0;padding-right:8px"><h3>Earnings</h3>'
            .$list($s['earnings'], 'Total earnings', $s['totalEarnings']).'</td>'
            .'<td style="width:50%;vertical-align:top;border:0"><h3>Deductions</h3>'
            .$list($s['deductions'], 'Total deductions', $s['totalDeductions']).'</td></tr></table>';
        $h .= '<table class="net" style="margin-top:12px"><tr><td>Net payable</td><td class="r">'.self::money($s['netPayable']).'</td></tr></table>';
        if ($s['incentive']['amount'] !== null) {
            $h .= '<div class="note">Incentive: '.($s['incentive']['eligible'] ? 'eligible' : 'not eligible — '.self::e(implode('; ', $s['incentive']['reasons']))).'</div>';
        }
        foreach ($r['notes'] as $n) {
            $h .= '<div class="note">'.self::e($n).'</div>';
        }
        $h .= '<div class="note">This is a computer-generated document.</div>';

        return self::render($h, 'portrait');
    }

    /** Complete payroll PDF: one page per employee (day-wise register + salary calculation), then the summary table. */
    public static function completePayrollPdf(array $summary, array $ledgers): string
    {
        $today = \App\Services\Ledger\MonthLedger::todayKey();
        $h = '';
        foreach ($ledgers as $l) {
            $e = $l['employee'];
            $h .= self::head($summary).'<h3>'.self::e($e['code'].' · '.$e['name']).'</h3>'
                .'<div class="meta">Department: '.self::e($e['department'] ?: ReportFormat::DASH).' · Designation: '.self::e($e['designation'] ?: ReportFormat::DASH)
                .' · Monthly gross: '.self::money($l['grossMonthly']).' · Calendar days: '.$l['calendarDays'].' · Per-day salary: '.self::money($l['dailySalary']).'</div>';
            $h .= '<table><thead><tr><th>Date</th><th>Day</th><th>Status</th><th>Late</th><th>In</th><th>Out</th><th>Hours</th><th>OT</th><th>Holiday / WO</th><th class="r">Earning</th></tr></thead><tbody>';
            foreach ($l['days'] as $d) {
                $h .= '<tr><td>'.CarbonImmutable::parse($d['date'])->format('d M').'</td><td>'.self::e(substr($d['dayName'], 0, 3)).'</td>'
                    .'<td>'.self::e(ReportFormat::dayStatusLabel($d)).'</td><td>'.self::e(ReportFormat::lateLabel($d)).'</td>'
                    .'<td>'.self::e(ReportFormat::time($d['checkInAt'])).'</td><td>'.self::e(ReportFormat::outLabel($d, $today)).'</td>'
                    .'<td>'.self::e(ReportFormat::minutes($d['workMinutes'])).'</td><td>'.self::e($d['overtimeMinutes'] > 0 ? ReportFormat::minutes($d['overtimeMinutes']) : '').'</td>'
                    .'<td>'.self::e(ReportFormat::dayOffLabel($d)).'</td><td class="r">'.($d['counted'] && $d['earning'] !== null ? self::money($d['earning']) : '').'</td></tr>';
            }
            $h .= '</tbody></table>';
            $c = $l['counts'];
            $h .= '<div class="meta" style="margin-top:6px">Present '.$c['present'].' · Absent '.$c['absent'].' · Half days '.$c['halfDays'].' (late-mark '.$c['lateHalfDays'].')'
                .' · Late marks '.$c['late'].' · PL '.$c['paidLeave'].' · ULOB '.$c['ulob'].' (+'.$c['ulobPenaltyDays'].' penalty)'
                .' · Paid/unpaid holidays '.$c['paidHolidays'].'/'.$c['unpaidHolidays'].' · Paid/unpaid WO '.$c['paidWeeklyOffs'].'/'.$c['unpaidWeeklyOffs']
                .' · Working '.ReportFormat::minutes($c['workMinutes']).' · Overtime (not paid) '.ReportFormat::minutes($c['overtimeMinutes']).' · <b>Paid days '.$l['paidDays'].'</b></div>';
            $rows = [['Monthly earnings (gross × '.$l['paidDays'].' ÷ '.$l['calendarDays'].')', $l['earnings']['base'] ?? null],
                ['Incentive'.($l['netPayable'] !== null ? ($l['incentive']['eligible'] ? ' (eligible)' : ' (not eligible: '.implode('; ', $l['incentive']['reasons']).')') : ''), $l['earnings']['incentive'] ?? null]];
            foreach ($l['earnings']['extra'] ?? [] as $x) {
                $rows[] = [$x['name'], $x['amount']];
            }
            $rows[] = ['<b>Total earnings</b>', $l['totalEarnings']];
            $d = $l['deductions'];
            foreach ([['PF', 'pf'], ['TDS'.($d ? ' ('.$d['tdsBasis'].')' : ''), 'tds'], ['Security deposit', 'esd'], ['ESI', 'esi'], ['PT', 'pt']] as [$n, $k]) {
                $rows[] = [$n, $d[$k] ?? null];
            }
            foreach ($d['other'] ?? [] as $o) {
                $rows[] = [$o['name'], $o['amount']];
            }
            $rows[] = ['<b>Total deductions</b>', $l['totalDeductions']];
            $h .= '<table class="box" style="width:60%;margin-top:6px">';
            foreach ($rows as [$n, $v]) {
                $h .= '<tr><td>'.(str_starts_with($n, '<b>') ? $n : self::e($n)).'</td><td class="r">'.self::money($v).'</td></tr>';
            }
            $h .= '<tr class="tot"><td>NET PAYABLE</td><td class="r">'.self::money($l['netPayable']).'</td></tr></table>';
            $h .= '<div class="pb"></div>';
        }
        $h .= self::head($summary).self::table($summary);

        return self::render($h, 'landscape');
    }
}
