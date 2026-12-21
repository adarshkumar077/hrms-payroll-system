<?php

namespace App\Services\Reports;

use App\Services\Ledger\MonthLedger;
use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as XlDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Monthly attendance + payroll workbook (docs/ATTENDANCE-PAYROLL-RULES.md).
 *
 * Sheet "Payroll Register": one block per employee — header, date-wise attendance, month summary,
 * salary calculation (Excel formulas over the ledger inputs), each deduction, net payable.
 * Sheet "Summary": one row per employee (formulas pointing at the register) + TOTAL, and a check
 * against the month's payroll run. Every number comes from MonthLedger; null money prints "—".
 */
final class MonthlyWorkbook
{
    public const MONEY = '"₹"#,##0.00';

    private const NUM = 'General';

    private const REG = 'Payroll Register';

    private const DARK = '1A6B54';

    private const LIGHT = 'E8F3EF';

    private const HEAD = 'CFE5DC';

    private Worksheet $ws;

    private int $row = 1;

    /** @var array<int, array<string, mixed>> per employee: register cell refs for the Summary sheet */
    private array $refs = [];

    private string $today;

    /**
     * @param  array<int, array>  $ledgers  MonthLedger::forCompany()/forEmployee() results
     * @param  array|null  $run  ['status'=>string,'netTotal'=>float,'lines'=>[employeeId=>net]] when a payroll run exists
     */
    public function build(string $companyName, int $year, int $month, array $ledgers, ?array $run = null): string
    {
        $this->today = MonthLedger::todayKey();
        $book = new Spreadsheet;
        $book->getProperties()->setCreator($companyName)->setTitle('Attendance & Payroll '.ReportFormat::monthLabel($year, $month));
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);

        $this->ws = $book->getActiveSheet();
        $this->ws->setTitle(self::REG);
        $this->register($companyName, $year, $month, $ledgers);

        $summary = $book->createSheet();
        $summary->setTitle('Summary');
        $this->summary($summary, $companyName, $year, $month, $ledgers, $run);

        $book->setActiveSheetIndex(0);
        $tmp = tempnam(sys_get_temp_dir(), 'wb');
        (new Xlsx($book))->save($tmp);
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        $book->disconnectWorksheets();
        unset($book, $summary, $this->ws);
        $this->refs = [];
        gc_collect_cycles();

        return $bytes;
    }

    // ── Payroll Register ───────────────────────────────────────────────────────────────

    private function register(string $companyName, int $year, int $month, array $ledgers): void
    {
        $ws = $this->ws;
        foreach (['A' => 13, 'B' => 11, 'C' => 22, 'D' => 14, 'E' => 11, 'F' => 22, 'G' => 13, 'H' => 11, 'I' => 30, 'J' => 15] as $c => $w) {
            $ws->getColumnDimension($c)->setWidth($w);
        }
        $this->titleRows($ws, $companyName, 'Attendance & Payroll Register — '.ReportFormat::monthLabel($year, $month), 'J');
        $this->row = 5;

        if ($ledgers === []) {
            $this->text("A{$this->row}", 'No employees for this period.');
        }
        foreach ($ledgers as $i => $l) {
            if ($i > 0) {
                $ws->setBreak('A'.($this->row - 1), Worksheet::BREAK_ROW);
            }
            $this->employeeBlock($l);
            $this->row += 2;
        }

        $ws->freezePane('A4');
        $this->printSetup($ws, 3);
    }

    private function employeeBlock(array $l): void
    {
        $ws = $this->ws;
        $e = $l['employee'];
        $hasPay = $l['netPayable'] !== null;
        $ref = ['ledger' => $l];

        // a. header
        $r = $this->row;
        $this->text("A{$r}", trim(($e['code'] ? $e['code'].' · ' : '').$e['name']));
        $ws->mergeCells("A{$r}:J{$r}");
        $this->band("A{$r}:J{$r}", self::DARK, true, 'FFFFFF', 12);
        $r++;
        $this->pair($r, 'A', 'Employee ID', 'B', $e['code'], 'C');
        $this->pair($r, 'D', 'Department', 'E', $e['department'] ?: ReportFormat::DASH, 'F');
        $this->pair($r, 'G', 'Designation', 'H', $e['designation'] ?: ReportFormat::DASH, 'J');
        $r++;
        $this->pair($r, 'A', 'Monthly Gross', 'B', $l['grossMonthly'], 'C', true);
        $this->pair($r, 'D', 'Calendar days', 'E', $l['calendarDays'], 'F');
        $this->pair($r, 'G', 'Per-day salary', 'H', $l['dailySalary'], 'J', true);
        $grossCell = "B{$r}";
        $daysCell = "E{$r}";
        $this->border("A".($r - 1).":J{$r}");
        $r += 2;

        // b. date-wise attendance
        $heads = ['Date', 'Day', 'Status', 'Late', 'In', 'Out', 'Working hours', 'Overtime', 'Holiday / Weekly off', 'Day earning'];
        foreach ($heads as $k => $h) {
            $this->text(chr(65 + $k).$r, $h);
        }
        $this->band("A{$r}:J{$r}", self::HEAD, true);
        $first = $r + 1;
        foreach ($l['days'] as $d) {
            $r++;
            $ws->setCellValue("A{$r}", XlDate::PHPToExcel(CarbonImmutable::parse($d['date'], 'UTC')));
            $ws->getStyle("A{$r}")->getNumberFormat()->setFormatCode('dd-mmm-yyyy');
            $this->text("B{$r}", $d['dayName']);
            $this->text("C{$r}", ReportFormat::dayStatusLabel($d));
            $this->text("D{$r}", ReportFormat::lateLabel($d));
            $this->text("E{$r}", ReportFormat::time($d['checkInAt']));
            $this->text("F{$r}", ReportFormat::outLabel($d, $this->today));
            $this->text("G{$r}", ReportFormat::minutes($d['workMinutes']));
            $this->text("H{$r}", $d['overtimeMinutes'] > 0 ? ReportFormat::minutes($d['overtimeMinutes']) : null);
            $this->text("I{$r}", ReportFormat::dayOffLabel($d));
            if ($d['counted'] && $d['earning'] !== null) {
                $ws->setCellValue("J{$r}", (float) $d['earning']);
            }
            if (! $d['counted']) {
                $ws->getStyle("A{$r}:J{$r}")->getFont()->getColor()->setRGB('8A8A8A');
            } elseif (in_array($d['status'], ['A', 'ULOB'], true)) {
                $ws->getStyle("C{$r}")->getFont()->getColor()->setRGB('B42318');
            } elseif (in_array($d['status'], ['WO', 'PH', 'H'], true)) {
                $ws->getStyle("A{$r}:J{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F5F7F6');
            }
        }
        $ws->getStyle("J{$first}:J{$r}")->getNumberFormat()->setFormatCode(self::MONEY);
        $this->border("A".($first - 1).":J{$r}");
        $r += 2;

        // c. month summary (two columns of label/value)
        $c = $l['counts'];
        $missing = count(array_filter($l['days'], fn ($d) => $d['counted'] && ReportFormat::isMissingCheckout($d, $this->today)));
        $items = [
            ['Present', $c['present']], ['Absent', $c['absent']],
            ['Half days', $c['halfDays']], ['  of which late-mark half days', $c['lateHalfDays']],
            ['Late marks', $c['late']], ['Paid leave (PL)', $c['paidLeave']],
            ['Unpaid leave (ULOB)', $c['ulob']], ['ULOB penalty days', $c['ulobPenaltyDays']],
            ['Paid holidays', $c['paidHolidays']], ['Unpaid holidays', $c['unpaidHolidays']],
            ['Paid weekly offs', $c['paidWeeklyOffs']], ['Unpaid weekly offs', $c['unpaidWeeklyOffs']],
            ['Missing checkouts', $missing], ['Total working hours', ReportFormat::minutes($c['workMinutes'])],
            ['Total overtime (shown only, not paid)', ReportFormat::minutes($c['overtimeMinutes'])], ['Paid days', $l['paidDays']],
        ];
        $this->text("A{$r}", 'Attendance summary');
        $ws->mergeCells("A{$r}:J{$r}");
        $this->band("A{$r}:J{$r}", self::HEAD, true);
        $top = $r + 1;
        foreach (array_chunk($items, 2) as [$left, $right]) {
            $r++;
            $this->labelValue($r, 'A', 'C', 'D', 'E', $left[0], $left[1]);
            $this->labelValue($r, 'F', 'H', 'I', 'J', $right[0], $right[1]);
        }
        $ws->getStyle("D{$top}:D{$r}")->getNumberFormat()->setFormatCode(self::NUM);
        $ws->getStyle("I{$top}:I{$r}")->getNumberFormat()->setFormatCode(self::NUM);
        $this->border('A'.($top - 1).":J{$r}");
        $r += 2;

        // d. salary calculation
        $this->text("A{$r}", 'Salary calculation');
        $ws->mergeCells("A{$r}:J{$r}");
        $this->band("A{$r}:J{$r}", self::HEAD, true);
        $secTop = $r;
        $line = function (string $label, mixed $value, ?string $note = null, bool $money = true, bool $bold = false) use (&$r, $ws) {
            $r++;
            $this->text("A{$r}", $label);
            $ws->mergeCells("A{$r}:C{$r}");
            $ws->mergeCells("D{$r}:E{$r}");
            if ($value === null) {
                $this->text("D{$r}", ReportFormat::DASH);
                $ws->getStyle("D{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            } else {
                $ws->setCellValue("D{$r}", is_string($value) && str_starts_with($value, '=') ? $value : (float) $value);
                $ws->getStyle("D{$r}")->getNumberFormat()->setFormatCode($money ? self::MONEY : self::NUM);
            }
            if ($note !== null) {
                $this->text("F{$r}", $note);
                $ws->mergeCells("F{$r}:J{$r}");
                $ws->getStyle("F{$r}")->getFont()->setItalic(true)->getColor()->setRGB('555555');
            }
            if ($bold) {
                $ws->getStyle("A{$r}:J{$r}")->getFont()->setBold(true);
            }

            return "D{$r}";
        };

        $g = $line('Monthly gross', $hasPay ? "={$grossCell}" : null, $hasPay ? null : 'No salary configured');
        $p = $line('Paid days', $l['paidDays'], 'Day pay fractions − ULOB penalty days', false);
        $cd = $line('Calendar days', "={$daysCell}", null, false);
        $earn = $line('Monthly earnings', $hasPay ? "=ROUND({$g}*{$p}/{$cd},2)" : null, 'ROUND(Gross × Paid days ÷ Calendar days, 2)');
        $inc = $l['incentive'];
        $incNote = $hasPay ? ($inc['eligible'] ? 'Eligible: Y' : 'Eligible: N — '.implode('; ', $inc['reasons'])) : null;
        $incCell = $line('Attendance incentive', $hasPay ? $l['earnings']['incentive'] : null, $incNote);
        $extraCells = [];
        foreach ($hasPay ? $l['earnings']['extra'] : [] as $x) {
            $extraCells[] = $line($x['name'], $x['amount'], 'Other earning');
        }
        $lastEarn = $extraCells ? end($extraCells) : $incCell;
        $te = $line('Total earnings', $hasPay ? "=SUM({$earn}:{$lastEarn})" : null, null, true, true);
        $this->border("A{$secTop}:J{$r}");
        $r += 2;

        // e. deductions
        $this->text("A{$r}", 'Deductions');
        $ws->mergeCells("A{$r}:J{$r}");
        $this->band("A{$r}:J{$r}", self::HEAD, true);
        $secTop = $r;
        $dd = $l['deductions'];
        $pf = $line('Provident Fund (PF)', $dd['pf'] ?? null);
        $tds = $line('TDS', $dd['tds'] ?? null, $hasPay ? $dd['tdsBasis'] : null);
        $esd = $line('Security deposit (ESD)', $dd['esd'] ?? null);
        $esi = $line('ESI', $dd['esi'] ?? null);
        $pt = $line('Professional tax (PT)', $dd['pt'] ?? null);
        $otherCells = [];
        foreach ($hasPay ? $dd['other'] : [] as $o) {
            $otherCells[] = $line($o['name'], $o['amount'], 'Other deduction');
        }
        $lastDed = $otherCells ? end($otherCells) : $pt;
        $td = $line('Total deductions', $hasPay ? "=SUM({$pf}:{$lastDed})" : null, null, true, true);
        $this->border("A{$secTop}:J{$r}");
        $r += 2;

        // f. net payable
        $r--;
        $net = $line('NET PAYABLE', $hasPay ? "={$te}-{$td}" : null, $hasPay ? 'Total earnings − Total deductions' : 'No salary configured', true, true);
        $this->band("A{$r}:J{$r}", self::LIGHT, true, self::DARK, 12);
        $this->border("A{$r}:J{$r}", Border::BORDER_MEDIUM);

        $this->row = $r + 1;
        $this->refs[] = $ref + compact('g', 'p', 'earn', 'incCell', 'te', 'pf', 'tds', 'esd', 'esi', 'pt', 'td', 'net', 'extraCells', 'otherCells');
    }

    // ── Summary ───────────────────────────────────────────────────────────────────────

    private function summary(Worksheet $ws, string $companyName, int $year, int $month, array $ledgers, ?array $run): void
    {
        $cols = ['Code', 'Employee', 'Department', 'Monthly gross', 'Paid days', 'Monthly earnings', 'Incentive', 'Other earnings',
            'Total earnings', 'PF', 'TDS', 'Security deposit', 'ESI', 'PT', 'Other deductions', 'Total deductions', 'Net payable'];
        if ($run) {
            $cols[] = 'Payroll run net';
        }
        $last = chr(64 + count($cols));
        $this->titleRows($ws, $companyName, 'Payroll Summary — '.ReportFormat::monthLabel($year, $month), $last);
        $h = 5;
        foreach ($cols as $i => $c) {
            $this->textOn($ws, chr(65 + $i).$h, $c);
        }
        $this->bandOn($ws, "A{$h}:{$last}{$h}", self::HEAD, true);
        $ws->getStyle("A{$h}:{$last}{$h}")->getAlignment()->setWrapText(true);
        foreach (range('A', $last) as $c) {
            $ws->getColumnDimension($c)->setWidth(match ($c) { 'A' => 10, 'B' => 24, 'C' => 16, default => 14 });
        }

        $reg = "'".self::REG."'!";
        $r = $h;
        foreach ($this->refs as $ref) {
            $r++;
            $l = $ref['ledger'];
            $hasPay = $l['netPayable'] !== null;
            $this->textOn($ws, "A{$r}", $l['employee']['code']);
            $this->textOn($ws, "B{$r}", $l['employee']['name']);
            $this->textOn($ws, "C{$r}", $l['employee']['department'] ?: ReportFormat::DASH);
            $ws->setCellValue("E{$r}", '='.$reg.$ref['p']);
            $sumOf = fn (array $cells) => $cells ? '=SUM('.$reg.reset($cells).':'.end($cells).')' : 0;
            $vals = [
                'D' => '='.$reg.$ref['g'], 'F' => '='.$reg.$ref['earn'], 'G' => '='.$reg.$ref['incCell'],
                'H' => $sumOf($ref['extraCells']), 'I' => '='.$reg.$ref['te'], 'J' => '='.$reg.$ref['pf'],
                'K' => '='.$reg.$ref['tds'], 'L' => '='.$reg.$ref['esd'], 'M' => '='.$reg.$ref['esi'], 'N' => '='.$reg.$ref['pt'],
                'O' => $sumOf($ref['otherCells']), 'P' => '='.$reg.$ref['td'], 'Q' => '='.$reg.$ref['net'],
            ];
            foreach ($vals as $c => $v) {
                if ($hasPay) {
                    $ws->setCellValue("{$c}{$r}", $v);
                } else {
                    $this->textOn($ws, "{$c}{$r}", ReportFormat::DASH);
                    $ws->getStyle("{$c}{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                }
            }
            if ($run) {
                $runNet = $run['lines'][$l['employee']['id']] ?? null;
                $runNet === null ? $this->textOn($ws, "R{$r}", ReportFormat::DASH) : $ws->setCellValue("R{$r}", (float) $runNet);
            }
        }
        $first = $h + 1;
        $lastRow = max($r, $h);
        $r++;
        $total = $r;
        $this->textOn($ws, "A{$r}", 'TOTAL');
        $ws->mergeCells("A{$r}:C{$r}");
        foreach (range('D', $last) as $c) {
            if ($c === 'E') {
                continue;
            }
            $ws->setCellValue("{$c}{$r}", $lastRow >= $first ? "=SUM({$c}{$first}:{$c}{$lastRow})" : 0);
        }
        $this->bandOn($ws, "A{$r}:{$last}{$r}", self::LIGHT, true);
        $ws->getStyle("D{$first}:{$last}{$r}")->getNumberFormat()->setFormatCode(self::MONEY);
        $ws->getStyle("E{$first}:E{$r}")->getNumberFormat()->setFormatCode(self::NUM);
        $this->borderOn($ws, "A{$h}:{$last}{$r}");

        // payroll run check
        $r += 2;
        $this->textOn($ws, "A{$r}", 'Payroll run');
        $ws->mergeCells("A{$r}:C{$r}");
        $this->textOn($ws, "D{$r}", $run ? $run['status'] : 'No payroll run generated for this month');
        $ws->getStyle("A{$r}")->getFont()->setBold(true);
        $r++;
        $this->textOn($ws, "A{$r}", 'Payroll run net payable');
        $ws->mergeCells("A{$r}:C{$r}");
        $ws->getStyle("A{$r}")->getFont()->setBold(true);
        $runRow = $r;
        if ($run) {
            $ws->setCellValue("D{$r}", (float) $run['netTotal']);
            $ws->getStyle("D{$r}")->getNumberFormat()->setFormatCode(self::MONEY);
        } else {
            $this->textOn($ws, "D{$r}", ReportFormat::DASH);
        }
        $r++;
        $this->textOn($ws, "A{$r}", 'Matches payroll');
        $ws->mergeCells("A{$r}:C{$r}");
        $ws->getStyle("A{$r}:D{$r}")->getFont()->setBold(true);
        if ($run) {
            $ws->setCellValue("D{$r}", "=IF(ROUND(Q{$total}-D{$runRow},2)=0,\"YES\",\"NO\")");
        } else {
            $this->textOn($ws, "D{$r}", ReportFormat::DASH);
        }
        $this->borderOn($ws, 'A'.($runRow - 1).":D{$r}");

        $ws->freezePane('D'.($h + 1));
        $this->printSetup($ws, $h);
    }

    // ── cell helpers ──────────────────────────────────────────────────────────────────

    private function titleRows(Worksheet $ws, string $company, string $title, string $lastCol): void
    {
        $this->textOn($ws, 'A1', $company);
        $this->textOn($ws, 'A2', $title);
        $this->textOn($ws, 'A3', 'Generated '.ReportFormat::generatedAt().' · Amounts in ₹ · "—" = not available (no salary configured / no data)');
        foreach ([1, 2, 3] as $r) {
            $ws->mergeCells("A{$r}:{$lastCol}{$r}");
        }
        $ws->getStyle('A1')->getFont()->setBold(true)->setSize(16)->getColor()->setRGB(self::DARK);
        $ws->getStyle('A2')->getFont()->setBold(true)->setSize(12);
        $ws->getStyle('A3')->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('666666');
    }

    private function printSetup(Worksheet $ws, int $repeatTo): void
    {
        $ws->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(1, $repeatTo);
        $ws->getPageMargins()->setTop(0.5)->setBottom(0.5)->setLeft(0.4)->setRight(0.4);
        $ws->setShowGridlines(false);
        $ws->setPrintGridlines(false);
        $ws->getHeaderFooter()->setOddFooter('&L&8&A&R&8Page &P of &N');
    }

    private function pair(int $r, string $lc, string $label, string $vc, mixed $value, string $vEnd, bool $money = false): void
    {
        $ws = $this->ws;
        $this->text("{$lc}{$r}", $label);
        $ws->getStyle("{$lc}{$r}")->getFont()->setBold(true);
        $ws->getStyle("{$lc}{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::LIGHT);
        if ($vc !== $vEnd) {
            $ws->mergeCells("{$vc}{$r}:{$vEnd}{$r}");
        }
        if ($value === null) {
            $this->text("{$vc}{$r}", ReportFormat::DASH);
        } elseif (is_int($value) || is_float($value)) {
            $ws->setCellValue("{$vc}{$r}", $value);
            $ws->getStyle("{$vc}{$r}")->getNumberFormat()->setFormatCode($money ? self::MONEY : self::NUM);
        } else {
            $this->text("{$vc}{$r}", (string) $value);
        }
        $ws->getStyle("{$vc}{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
    }

    private function labelValue(int $r, string $l1, string $l2, string $v1, string $v2, ?string $label, mixed $value): void
    {
        if ($label === null) {
            return;
        }
        $ws = $this->ws;
        $this->text("{$l1}{$r}", $label);
        $ws->mergeCells("{$l1}{$r}:{$l2}{$r}");
        if ($v1 !== $v2 && $v2 !== 'J') {
            $ws->mergeCells("{$v1}{$r}:{$v2}{$r}");
        }
        if (is_int($value) || is_float($value)) {
            $ws->setCellValue("{$v1}{$r}", $value);
        } else {
            $this->text("{$v1}{$r}", $value ?? ReportFormat::DASH);
        }
        $ws->getStyle("{$v1}{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
    }

    private function text(string $addr, ?string $v): void
    {
        $this->textOn($this->ws, $addr, $v);
    }

    private function textOn(Worksheet $ws, string $addr, ?string $v): void
    {
        if ($v === null || $v === '') {
            return;
        }
        $ws->setCellValueExplicit($addr, $v, DataType::TYPE_STRING);
    }

    private function band(string $range, string $rgb, bool $bold = false, string $font = '000000', int $size = 10): void
    {
        $this->bandOn($this->ws, $range, $rgb, $bold, $font, $size);
    }

    private function bandOn(Worksheet $ws, string $range, string $rgb, bool $bold = false, string $font = '000000', int $size = 10): void
    {
        $st = $ws->getStyle($range);
        $st->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($rgb);
        $st->getFont()->setBold($bold)->setSize($size)->getColor()->setRGB($font);
    }

    private function border(string $range, string $style = Border::BORDER_THIN): void
    {
        $this->borderOn($this->ws, $range, $style);
    }

    private function borderOn(Worksheet $ws, string $range, string $style = Border::BORDER_THIN): void
    {
        $ws->getStyle($range)->getBorders()->getAllBorders()->setBorderStyle($style)->getColor()->setRGB('B7C9C2');
    }
}
