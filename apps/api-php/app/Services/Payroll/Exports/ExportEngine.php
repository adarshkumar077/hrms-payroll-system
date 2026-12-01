<?php

namespace App\Services\Payroll\Exports;

use App\Support\Money;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Port of the parts of apps/api/src/common/export.engine.ts the payroll exports use
 * (slug, csvCell, rowsToCsv, rowsToXlsx, buildExport for csv / excel).
 * Returns ['filename', 'content', 'contentType'].
 */
final class ExportEngine
{
    public static function slug(string $title): string
    {
        return preg_replace('/[^a-z0-9_-]/', '', strtolower(preg_replace('/\s+/u', '_', $title)));
    }

    /** JS String(v) for the scalar cell values we produce. */
    private static function jsString(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_float($v)) {
            return floor($v) == $v && abs($v) < 1e21 ? (string) (int) $v : (string) json_encode($v);
        }

        return (string) $v;
    }

    /** One CSV cell; text that looks like a formula gets a leading apostrophe (CSV injection). */
    public static function csvCell(mixed $v): string
    {
        $s = self::jsString($v);
        if (is_string($v) && preg_match('/^[=+\-@\t\r]/', $s)) {
            $s = "'".$s;
        }

        return preg_match('/[",\n\r]/', $s) ? '"'.str_replace('"', '""', $s).'"' : $s;
    }

    /** @param list<array<string,mixed>> $rows */
    public static function rowsToCsv(array $rows): string
    {
        if (! $rows) {
            return '';
        }
        $keys = array_keys($rows[0]);
        $lines = [implode(',', array_map(fn ($k) => self::csvCell($k), $keys))];
        foreach ($rows as $r) {
            $lines[] = implode(',', array_map(fn ($k) => self::csvCell($r[$k] ?? null), $keys));
        }

        return implode("\n", $lines);
    }

    /** @param list<array<string,mixed>> $rows */
    public static function rowsToXlsx(string $title, array $rows): string
    {
        $wb = new Spreadsheet;
        $wb->getProperties()->setCreator('EITF HRMS');
        $sheet = $wb->getActiveSheet();
        $sheetTitle = mb_substr($title, 0, 28);
        $sheet->setTitle($sheetTitle !== '' ? str_replace(['*', ':', '/', '\\', '?', '[', ']'], ' ', $sheetTitle) : 'Sheet1');
        if (! $rows) {
            $sheet->fromArray([['No data']]);
        } else {
            $keys = array_keys($rows[0]);
            $data = [$keys];
            foreach ($rows as $r) {
                $data[] = array_map(fn ($k) => ($r[$k] ?? null) === null ? '' : $r[$k], $keys);
            }
            $sheet->fromArray($data, null, 'A1', true);
            $lastCol = Coordinate::stringFromColumnIndex(count($keys));
            $head = $sheet->getStyle("A1:{$lastCol}1");
            $head->getFont()->setBold(true)->getColor()->setARGB('FF1A6B54');
            $head->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE8F3EF');
            foreach ($keys as $i => $_) {
                $max = 10;
                foreach ($data as $row) {
                    $len = mb_strlen(self::jsString($row[$i]));
                    if ($len > $max) {
                        $max = min(40, $len);
                    }
                }
                $sheet->getColumnDimensionByColumn($i + 1)->setWidth($max + 2);
            }
        }
        ob_start();
        (new Xlsx($wb))->save('php://output');

        return (string) ob_get_clean();
    }

    /**
     * @param  'csv'|'excel'  $format
     * @return array{filename:string,content:string,contentType:string}
     */
    public static function build(string $format, string $title, array $rawRows): array
    {
        $rows = Money::serializeMoney($rawRows);
        $base = self::slug($title) ?: 'export';
        if ($format === 'csv') {
            return ['filename' => "{$base}.csv", 'content' => self::rowsToCsv($rows), 'contentType' => 'text/csv; charset=utf-8'];
        }

        return [
            'filename' => "{$base}.xlsx",
            'content' => self::rowsToXlsx($title, $rows),
            'contentType' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];
    }
}
