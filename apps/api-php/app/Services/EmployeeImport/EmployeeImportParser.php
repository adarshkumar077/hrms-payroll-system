<?php

namespace App\Services\EmployeeImport;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Port of apps/api/src/employee-import/employee-import.parser.ts: parsing and validation of the
 * employee master file (.xlsx or .csv). Pure functions, no database access. Values are never logged.
 */
final class EmployeeImportParser
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MAX_ROWS = 5000;

    /** canonical field => accepted header aliases (case / spacing / punctuation insensitive). */
    private const ALIASES = [
        'employeeCode' => ['employee id', 'emp id', 'employee code', 'emp code', 'code', 'employee no', 'employee number', 'staff id'],
        'fullName' => ['full name', 'name', 'employee name'],
        'firstName' => ['first name', 'given name'],
        'lastName' => ['last name', 'surname', 'family name'],
        'mobile' => ['mobile', 'mobile number', 'mobile no', 'phone', 'phone number', 'contact number', 'contact no'],
        'email' => ['email', 'email address', 'email id', 'official email', 'work email', 'e mail'],
        'joiningDate' => ['joining date', 'date of joining', 'doj', 'join date', 'joined on', 'date joined'],
        'department' => ['department', 'dept'],
        'designation' => ['designation', 'job title', 'title', 'position', 'role'],
        'grossMonthly' => ['gross monthly salary', 'monthly gross salary', 'monthly gross', 'gross salary', 'gross', 'monthly salary', 'salary'],
        'dateOfBirth' => ['date of birth', 'dob', 'birth date'],
        'gender' => ['gender', 'sex'],
    ];

    public const TEMPLATE_HEADERS = [
        'Employee ID', 'Full Name', 'Mobile Number', 'Email', 'Joining Date', 'Department', 'Designation',
        'Gross Monthly Salary', 'Date of Birth', 'Gender',
    ];

    private static function norm(string $h): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($h)));
    }

    /** @return array<int,array<int,mixed>> */
    public static function parseCsv(string $text): array
    {
        $out = [];
        $row = [];
        $cell = '';
        $q = false;
        $n = strlen($text);
        for ($i = 0; $i < $n; $i++) {
            $c = $text[$i];
            if ($q) {
                if ($c === '"' && ($text[$i + 1] ?? '') === '"') {
                    $cell .= '"';
                    $i++;
                } elseif ($c === '"') {
                    $q = false;
                } else {
                    $cell .= $c;
                }
            } elseif ($c === '"') {
                $q = true;
            } elseif ($c === ',') {
                $row[] = $cell;
                $cell = '';
            } elseif ($c === "\n" || $c === "\r") {
                if ($c === "\r" && ($text[$i + 1] ?? '') === "\n") {
                    $i++;
                }
                $row[] = $cell;
                $out[] = $row;
                $row = [];
                $cell = '';
            } else {
                $cell .= $c;
            }
        }
        if ($cell !== '' || $row) {
            $row[] = $cell;
            $out[] = $row;
        }

        return array_values(array_filter($out, fn ($r) => count(array_filter($r, fn ($c) => trim((string) $c) !== '')) > 0));
    }

    public static function detectKind(string $fileName, string $buf): ?string
    {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if ($ext === 'xlsx' && str_starts_with($buf, "PK\x03\x04")) {
            return 'xlsx';
        }
        if ($ext === 'csv' && ! str_contains($buf, "\0")) {
            return 'csv';
        }

        return null;
    }

    /**
     * @return array{mapping:array<string,string>,unknownColumns:string[],missingColumns:string[],rows:array<int,array{rowNumber:int,values:array<string,mixed>}>}
     */
    public static function parseFile(string $fileName, string $buf): array
    {
        $kind = self::detectKind($fileName, $buf);
        if (! $kind) {
            throw new \RuntimeException('Upload an .xlsx (Excel) or .csv file.');
        }
        if ($kind === 'xlsx') {
            $tmp = tempnam(sys_get_temp_dir(), 'imp');
            file_put_contents($tmp, $buf);
            try {
                $wb = IOFactory::createReader('Xlsx')->load($tmp);
            } catch (\Throwable) {
                throw new \RuntimeException('Could not read the Excel file.');
            } finally {
                @unlink($tmp);
            }
            $ws = $wb->getSheet(0);
            $grid = [];
            foreach ($ws->toArray(null, true, false, false) as $r) {
                if (count(array_filter($r, fn ($c) => $c !== null && $c !== '')) > 0) {
                    $grid[] = $r;
                }
            }
        } else {
            $text = $buf;
            if (str_starts_with($text, "\xEF\xBB\xBF")) {
                $text = substr($text, 3);
            }
            $grid = self::parseCsv($text);
        }
        if (! $grid) {
            throw new \RuntimeException('The file is empty.');
        }
        $header = array_map(fn ($h) => trim(self::str($h)), $grid[0]);
        $mapping = [];
        $colIndex = [];
        $unknown = [];
        foreach ($header as $i => $h) {
            if ($h === '') {
                continue;
            }
            $n = self::norm($h);
            $field = null;
            foreach (self::ALIASES as $f => $aliases) {
                if (in_array($n, $aliases, true)) {
                    $field = $f;
                    break;
                }
            }
            if ($field && ! isset($colIndex[$field])) {
                $mapping[$field] = $h;
                $colIndex[$field] = $i;
            } else {
                $unknown[] = $h;
            }
        }
        $missing = [];
        $need = [
            [['employeeCode'], 'Employee ID'], [['fullName', 'firstName'], 'Full Name (or First Name)'], [['mobile'], 'Mobile Number'],
            [['email'], 'Email'], [['joiningDate'], 'Joining Date'], [['department'], 'Department'],
            [['designation'], 'Designation'], [['grossMonthly'], 'Gross Monthly Salary'],
        ];
        foreach ($need as [$fields, $label]) {
            if (! array_filter($fields, fn ($f) => isset($colIndex[$f]))) {
                $missing[] = $label;
            }
        }
        $rows = [];
        foreach (array_slice($grid, 1) as $i => $r) {
            $values = [];
            foreach ($colIndex as $f => $idx) {
                $values[$f] = $r[$idx] ?? null;
            }
            $rows[] = ['rowNumber' => $i + 2, 'values' => $values];
        }

        return ['mapping' => $mapping, 'unknownColumns' => $unknown, 'missingColumns' => $missing, 'rows' => $rows];
    }

    public static function str(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_float($v) && is_finite($v) && floor($v) == $v && abs($v) < 1e21) {
            return trim(sprintf('%.0f', $v));
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }

        return trim((string) $v);
    }

    /** Accepts Excel serial numbers, YYYY-MM-DD, DD-MM-YYYY, DD/MM/YYYY, DD.MM.YYYY; rejects rolled-over dates. */
    public static function parseDate(mixed $v): ?string
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->format('Y-m-d');
        }
        if ((is_int($v) || is_float($v)) && $v > 20000 && $v < 80000) {
            return gmdate('Y-m-d', (int) floor(-2209161600 + $v * 86400));
        }
        $s = self::str($v);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:T.*)?$/', $s, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : null;
        }
        if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $s, $m)) {
            return checkdate((int) $m[2], (int) $m[1], (int) $m[3]) ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : null;
        }

        return null;
    }

    public static function normalizeMobile(mixed $v): ?string
    {
        $digits = (string) preg_replace('/[\s\-().]/', '', self::str($v));
        if (str_starts_with($digits, '+')) {
            $digits = substr($digits, 1);
        }
        if (preg_match('/^\d+\.0+$/', $digits)) {
            $digits = explode('.', $digits)[0];
        }
        if (! preg_match('/^\d+$/', $digits)) {
            return null;
        }
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return preg_match('/^[6-9]\d{9}$/', $digits) ? $digits : null;
    }

    private const EMAIL_RE = '/^[^\s@<>()",;:]+@[^\s@<>()",;:]+\.[A-Za-z]{2,}$/';

    /**
     * Validates one row (no DB). Duplicate / existing-record checks are done by the service.
     *
     * @param  array<string,mixed>  $v
     * @return array<string,mixed> CheckedRow
     */
    public static function validateRow(int $rowNumber, array $v): array
    {
        $errors = [];
        $err = function (string $field, string $msg) use (&$errors) {
            $errors[] = ['field' => $field, 'message' => $msg];
        };
        $code = self::str($v['employeeCode'] ?? null);
        $first = self::str($v['firstName'] ?? null);
        $last = self::str($v['lastName'] ?? null);
        $full = self::str($v['fullName'] ?? null);
        if ($first === '' && $full !== '') {
            $parts = preg_split('/\s+/', $full);
            $first = $parts[0];
            $last = $last !== '' ? $last : implode(' ', array_slice($parts, 1));
        }
        if ($code === '') {
            $err('Employee ID', 'required');
        } elseif (! preg_match('/^[A-Za-z0-9][A-Za-z0-9_\-\/]{0,29}$/', $code)) {
            $err('Employee ID', 'use letters, digits, - _ / (max 30)');
        }
        if ($first === '') {
            $err('Full Name', 'required');
        } elseif (preg_match('/^[=+\-@]/', $first) || mb_strlen($first) > 100) {
            $err('Full Name', 'invalid name');
        }

        $mobile = self::normalizeMobile($v['mobile'] ?? null);
        if (self::str($v['mobile'] ?? null) === '') {
            $err('Mobile Number', 'required');
        } elseif (! $mobile) {
            $err('Mobile Number', 'must be a valid 10-digit Indian mobile number');
        }

        $email = strtolower(self::str($v['email'] ?? null));
        if ($email === '') {
            $err('Email', 'required');
        } elseif (! preg_match(self::EMAIL_RE, $email) || strlen($email) > 254) {
            $err('Email', 'invalid email address');
        }

        $joining = self::parseDate($v['joiningDate'] ?? null);
        $today = gmdate('Y-m-d');
        $maxDate = gmdate('Y-m-d', time() + 366 * 86400);
        if (self::str($v['joiningDate'] ?? null) === '') {
            $err('Joining Date', 'required');
        } elseif (! $joining) {
            $err('Joining Date', 'unrecognised date (use DD-MM-YYYY or YYYY-MM-DD)');
        } elseif ($joining < '1950-01-01' || $joining > $maxDate) {
            $err('Joining Date', 'out of range');
        }

        $department = self::str($v['department'] ?? null);
        $designation = self::str($v['designation'] ?? null);
        if ($department === '') {
            $err('Department', 'required');
        }
        if ($designation === '') {
            $err('Designation', 'required');
        }

        $grossRaw = (string) preg_replace('/[₹,\s]|rs\.?|inr/iu', '', self::str($v['grossMonthly'] ?? null));
        $gross = is_numeric($grossRaw) ? (float) $grossRaw : NAN;
        if ($grossRaw === '') {
            $err('Gross Monthly Salary', 'required');
        } elseif (! is_finite($gross) || $gross <= 0 || $gross > 10_000_000) {
            $err('Gross Monthly Salary', 'must be a positive amount');
        }

        $dateOfBirth = null;
        if (self::str($v['dateOfBirth'] ?? null) !== '') {
            $dob = self::parseDate($v['dateOfBirth']);
            if (! $dob || $dob < '1930-01-01' || $dob > $today) {
                $err('Date of Birth', 'invalid date');
            } else {
                $dateOfBirth = $dob;
            }
        }
        $gender = null;
        if (self::str($v['gender'] ?? null) !== '') {
            $g = strtolower(self::str($v['gender']));
            $gender = str_starts_with($g, 'm') ? 'Male' : (str_starts_with($g, 'f') ? 'Female' : (str_starts_with($g, 't') ? 'Transgender' : null));
            if (! $gender) {
                $err('Gender', 'use Male, Female or Transgender');
            }
        }

        $name = implode(' ', array_filter([$first, $last], fn ($x) => $x !== ''));
        if ($errors) {
            return ['rowNumber' => $rowNumber, 'employeeCode' => $code, 'name' => $name, 'status' => 'error', 'errors' => $errors, 'data' => null];
        }

        return [
            'rowNumber' => $rowNumber, 'employeeCode' => $code, 'name' => $name, 'status' => 'ready', 'errors' => [],
            'data' => [
                'employeeCode' => $code, 'firstName' => $first, 'lastName' => $last !== '' ? $last : null, 'mobile' => $mobile,
                'email' => $email, 'joiningDate' => $joining, 'department' => $department, 'designation' => $designation,
                'grossMonthly' => round($gross * 100) / 100, 'dateOfBirth' => $dateOfBirth, 'gender' => $gender,
            ],
        ];
    }

    /** The downloadable .xlsx template (binary string). */
    public static function buildTemplate(): string
    {
        $wb = new Spreadsheet;
        $ws = $wb->getActiveSheet();
        $ws->setTitle('Employees');
        $ws->fromArray(self::TEMPLATE_HEADERS, null, 'A1');
        $ws->getStyle('A1:J1')->getFont()->setBold(true);
        foreach (range('A', 'J') as $c) {
            $ws->getColumnDimension($c)->setWidth(22);
        }
        $notes = $wb->createSheet();
        $notes->setTitle('Instructions');
        $lines = [
            'EITF HRMS – employee master import', '',
            'Required columns: Employee ID, Full Name, Mobile Number, Email, Joining Date, Department, Designation, Gross Monthly Salary',
            'Optional columns: Date of Birth, Gender (Male / Female / Transgender)',
            'Mobile Number: 10-digit Indian mobile (+91 / 0 prefixes are accepted). Must be unique.',
            "Email: the employee's own email. Mobile OTP login codes are sent here. Must be unique.",
            'Dates: DD-MM-YYYY, YYYY-MM-DD or an Excel date cell.',
            'Gross Monthly Salary: number only (commas and ₹ are ignored).',
            'Existing Employee IDs are never overwritten: they are reported and skipped.',
            'Keep this file confidential. Do not email it or upload it to other services.',
        ];
        foreach ($lines as $i => $l) {
            $notes->setCellValue('A'.($i + 1), $l);
        }
        $notes->getColumnDimension('A')->setWidth(120);
        $wb->setActiveSheetIndex(0);
        $tmp = tempnam(sys_get_temp_dir(), 'tpl');
        (new Xlsx($wb))->save($tmp);
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }
}
