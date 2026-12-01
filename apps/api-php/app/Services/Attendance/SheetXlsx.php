<?php

namespace App\Services\Attendance;

/**
 * Minimal dependency-free .xlsx writer (ZipArchive + inline strings) for the attendance export.
 * Sheets: "Attendance" (one row per employee-day) and "Summary" (per-employee status counts and
 * the late -> half-day conversion). Shared hosting has no spreadsheet library, hence no styling.
 */
final class SheetXlsx
{
    private const HEADERS = [
        'Employee Code', 'Employee Name', 'Department', 'Designation', 'Date', 'Day', 'Status', 'Late', 'Late Minutes',
        'In Time', 'Out Time', 'Working Hours', 'Overtime', 'Daily Salary', "Today's Earnings", 'Running Total',
        'Paid Day', 'Holiday', 'Remarks',
    ];

    /** @param array<int,array<string,mixed>> $rows rows of AttendanceService::attendanceSheet() */
    public static function build(string $companyName, int $year, int $month, int $lateToHalf, array $rows): string
    {
        $attendance = [[$companyName.' - Attendance & Payroll '.sprintf('%d-%02d', $year, $month)], [], self::HEADERS];
        $summary = [
            [$companyName.' - Monthly Summary '.sprintf('%d-%02d', $year, $month)], [],
            ['Employee Code', 'Employee Name', 'Present', 'Late', 'Half Day', 'Absent', 'Paid Leave', 'Week Off', 'Holiday', 'Late -> HD conversions (every '.$lateToHalf.' lates)', 'Gross Monthly', 'Total Earnings'],
        ];

        $agg = [];
        foreach ($rows as $r) {
            $attendance[] = [
                $r['employeeCode'], $r['employeeName'], $r['department'], $r['designation'], $r['date'], $r['dayName'],
                $r['status'], $r['isLate'] ? 'Yes' : 'No', $r['lateMinutes'], $r['inTime'], $r['outTime'], $r['workingHours'],
                $r['overtime'], $r['dailySalary'], $r['todaysEarnings'], $r['runningTotal'], $r['isPaid'] ? 'Yes' : 'No',
                $r['holidayName'], $r['checkOutLabel'],
            ];
            $a = &$agg[$r['employeeId']];
            $a ??= ['code' => $r['employeeCode'], 'name' => $r['employeeName'], 'P' => 0, 'L' => 0, 'HD' => 0, 'A' => 0, 'PL' => 0, 'WO' => 0, 'H' => 0,
                'lates' => 0, 'gross' => $r['grossMonthly'], 'earn' => 0];
            $s = $r['status'];
            if (in_array($s, ['P', 'WFH', 'OD'], true)) {
                $a['P']++;
            } elseif ($s === 'L') {
                $a['L']++;
            } elseif ($s === 'HD') {
                $a['HD']++;
            } elseif (in_array($s, ['A', 'ULOB'], true)) {
                $a['A']++;
            } elseif ($s === 'PL') {
                $a['PL']++;
            } elseif ($s === 'WO') {
                $a['WO']++;
            } elseif (in_array($s, ['H', 'PH'], true)) {
                $a['H']++;
            }
            if ($r['isLate']) {
                $a['lates']++;
            }
            $a['earn'] += (float) ($r['todaysEarnings'] ?? 0);
            unset($a);
        }
        foreach ($agg as $a) {
            $summary[] = [$a['code'], $a['name'], $a['P'], $a['L'], $a['HD'], $a['A'], $a['PL'], $a['WO'], $a['H'],
                intdiv($a['lates'], max(1, $lateToHalf)), $a['gross'], round($a['earn'], 2)];
        }

        return self::zip(['Attendance' => $attendance, 'Summary' => $summary]);
    }

    private static function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26).$s;
        }

        return $s;
    }

    private static function sheetXml(array $rows): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $ri => $row) {
            $x .= '<row r="'.($ri + 1).'">';
            foreach ($row as $ci => $v) {
                if ($v === null || $v === '') {
                    continue;
                }
                $ref = self::col($ci).($ri + 1);
                if (is_int($v) || is_float($v)) {
                    $x .= '<c r="'.$ref.'"><v>'.$v.'</v></c>';
                } else {
                    $x .= '<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</t></is></c>';
                }
            }
            $x .= '</row>';
        }

        return $x.'</sheetData></worksheet>';
    }

    /** @param array<string,array<int,array<int,mixed>>> $sheets */
    private static function zip(array $sheets): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'att');
        $zip = new \ZipArchive;
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
        $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        $rel = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $i = 1;
        foreach ($sheets as $name => $rows) {
            $ct .= '<Override PartName="/xl/worksheets/sheet'.$i.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $wb .= '<sheet name="'.$name.'" sheetId="'.$i.'" r:id="rId'.$i.'"/>';
            $rel .= '<Relationship Id="rId'.$i.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$i.'.xml"/>';
            $zip->addFromString('xl/worksheets/sheet'.$i.'.xml', self::sheetXml($rows));
            $i++;
        }
        $zip->addFromString('[Content_Types].xml', $ct.'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', $wb.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', $rel.'</Relationships>');
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }
}
