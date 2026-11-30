<?php

namespace App\Services\Reports;

use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Port of apps/api/src/common/export.engine.ts (csv / xlsx / print-ready HTML). */
final class ExportEngine
{
    public static function slug(string $title): string
    {
        $s = strtolower((string) preg_replace('/\s+/', '_', $title));

        return (string) preg_replace('/[^a-z0-9_-]/', '', $s);
    }

    /** JS String(v) semantics for scalars. */
    public static function str(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_float($v)) {
            $s = (string) json_encode($v);

            return str_ends_with($s, '.0') ? substr($s, 0, -2) : $s;
        }

        return (string) $v;
    }

    public static function csvCell(mixed $v): string
    {
        $s = self::str($v);
        if (is_string($v) && preg_match('/^[=+\-@\t\r]/', $s)) {
            $s = "'".$s;
        }

        return preg_match('/[",\n\r]/', $s) ? '"'.str_replace('"', '""', $s).'"' : $s;
    }

    /** @param array<int,array<string,mixed>> $rows */
    public static function rowsToCsv(array $rows): string
    {
        if (! $rows) {
            return '';
        }
        $keys = array_keys($rows[0]);
        $lines = [implode(',', array_map([self::class, 'csvCell'], $keys))];
        foreach ($rows as $r) {
            $lines[] = implode(',', array_map(fn ($k) => self::csvCell($r[$k] ?? null), $keys));
        }

        return implode("\n", $lines);
    }

    /** @param array<int,array<string,mixed>> $rows */
    public static function rowsToHtml(string $title, array $rows): string
    {
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $t = $e($title);
        if (! $rows) {
            return "<!DOCTYPE html><html><head><meta charset=\"utf-8\"/><title>{$t}</title></head><body><h1>{$t}</h1><p>No rows</p><script>window.onload=()=>setTimeout(()=>window.print(),200)</script></body></html>";
        }
        $keys = array_keys($rows[0]);
        $head = implode('', array_map(fn ($k) => '<th>'.$e($k).'</th>', $keys));
        $body = implode('', array_map(
            fn ($r) => '<tr>'.implode('', array_map(fn ($k) => '<td>'.$e(self::str($r[$k] ?? null)).'</td>', $keys)).'</tr>',
            $rows,
        ));
        $now = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.v\Z');
        $n = count($rows);

        return <<<HTML
<!DOCTYPE html><html><head><meta charset="utf-8"/><title>{$t}</title>
<style>
@page{size:A4 landscape;margin:12mm}
body{font-family:Segoe UI,system-ui,sans-serif;padding:16px;color:#0c1a16}
h1{color:#1a6b54;font-size:18px;margin:0 0 8px}
.meta{font-size:11px;color:#666;margin-bottom:12px}
table{border-collapse:collapse;width:100%}
th,td{border:1px solid #ccc;padding:5px 7px;font-size:10px}
th{background:#e8f3ef;text-align:left}
tr:nth-child(even){background:#fafafa}
@media print{button{display:none}}
</style></head><body>
<h1>{$t}</h1>
<p class="meta">EITF HRMS export · {$now} · {$n} row(s)</p>
<table><thead><tr>{$head}</tr></thead><tbody>{$body}</tbody></table>
<script>window.onload=()=>setTimeout(()=>window.print(),300)</script>
</body></html>
HTML;
    }

    /** @param array<int,array<string,mixed>> $rows */
    public static function rowsToXlsx(string $title, array $rows): string
    {
        $wb = new Spreadsheet;
        $wb->getProperties()->setCreator('EITF HRMS');
        $sheet = $wb->getActiveSheet();
        // Sheet names cannot contain : \ / ? * [ ] (ExcelJS throws on these; we replace them).
        $name = trim(substr((string) preg_replace('/[\\\\\/?*\[\]:]/', ' ', $title), 0, 28));
        $sheet->setTitle($name !== '' ? $name : 'Sheet1');
        if (! $rows) {
            $sheet->setCellValueExplicit('A1', 'No data', DataType::TYPE_STRING);
        } else {
            $keys = array_keys($rows[0]);
            $widths = [];
            $put = function (int $col, int $row, mixed $v) use ($sheet, &$widths): void {
                $addr = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col).$row;
                if (is_bool($v)) {
                    $sheet->setCellValueExplicit($addr, $v, DataType::TYPE_BOOL);
                } elseif (is_int($v) || is_float($v)) {
                    $sheet->setCellValueExplicit($addr, $v, DataType::TYPE_NUMERIC);
                } else {
                    $sheet->setCellValueExplicit($addr, (string) ($v ?? ''), DataType::TYPE_STRING);
                }
                $widths[$col] = max($widths[$col] ?? 10, min(40, strlen(self::str($v))));
            };
            foreach ($keys as $i => $k) {
                $put($i + 1, 1, $k);
            }
            $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($keys));
            $hdr = $sheet->getStyle("A1:{$last}1");
            $hdr->getFont()->setBold(true)->getColor()->setARGB('FF1A6B54');
            $hdr->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE8F3EF');
            foreach ($rows as $ri => $r) {
                foreach ($keys as $i => $k) {
                    $put($i + 1, $ri + 2, $r[$k] ?? '');
                }
            }
            foreach ($widths as $col => $w) {
                $sheet->getColumnDimensionByColumn($col)->setWidth($w + 2);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        try {
            (new Xlsx($wb))->save($path);

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    /** @return array{filename:string, content:string, contentType:string} */
    public static function build(string $format, string $title, array $rows): array
    {
        $base = self::slug($title) ?: 'export';
        if ($format === 'csv') {
            return ['filename' => "{$base}.csv", 'content' => self::rowsToCsv($rows), 'contentType' => 'text/csv; charset=utf-8'];
        }
        if ($format === 'excel') {
            return ['filename' => "{$base}.xlsx", 'content' => self::rowsToXlsx($title, $rows),
                'contentType' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
        }

        return ['filename' => "{$base}.html", 'content' => self::rowsToHtml($title, $rows), 'contentType' => 'text/html; charset=utf-8'];
    }
}
