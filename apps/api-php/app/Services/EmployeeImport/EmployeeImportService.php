<?php

namespace App\Services\EmployeeImport;

use App\Exceptions\ApiException;
use App\Models\Employee;
use App\Models\ImportJob;
use App\Services\Employees\EmployeePayrollService;
use App\Services\Employees\EmployeeService;
use App\Support\Audit;
use App\Support\AuthUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Port of apps/api/src/employee-import/employee-import.service.ts. Preview (SA/Admin/HR) validates and
 * records an ImportJob (counts + row-level error codes, no PII); commit (Super Admin only) needs the
 * same file (sha256), zero errors and a confirmed recent backup, then creates employees via the normal
 * EmployeeService path. Existing Employee IDs are never overwritten.
 */
final class EmployeeImportService
{
    private const ENTITY = 'employees-master';

    private const PREVIEW_VALID_HOURS = 24;

    private const BACKUP_MAX_AGE_HOURS = 24;

    public function __construct(
        private readonly EmployeeService $employees,
        private readonly EmployeePayrollService $payroll,
    ) {}

    public function template(): string
    {
        return EmployeeImportParser::buildTemplate();
    }

    /** @param array{name:string,size:int,content:string}|null $file */
    private function assertFile(?array $file): array
    {
        if (! $file || $file['content'] === '') {
            throw new ApiException(400, 'Choose the employee Excel (.xlsx) or .csv file.');
        }
        if ($file['size'] > EmployeeImportParser::MAX_BYTES) {
            throw new ApiException(400, 'File is larger than 5 MB.');
        }

        return $file;
    }

    /** @param array{name:string,size:int,content:string} $file @return array<string,mixed> */
    public function analyse(string $companyId, array $file): array
    {
        try {
            $parsed = EmployeeImportParser::parseFile($file['name'], $file['content']);
        } catch (\RuntimeException $e) {
            throw new ApiException(400, $e->getMessage());
        }
        if ($parsed['missingColumns']) {
            throw new ApiException(400, 'Missing required column(s): '.implode(', ', $parsed['missingColumns']).'. Download the template for the expected headers.');
        }
        if (count($parsed['rows']) === 0) {
            throw new ApiException(400, 'The file has no employee rows.');
        }
        if (count($parsed['rows']) > EmployeeImportParser::MAX_ROWS) {
            throw new ApiException(400, 'At most '.EmployeeImportParser::MAX_ROWS.' rows per file.');
        }

        $rows = array_map(fn ($r) => EmployeeImportParser::validateRow($r['rowNumber'], $r['values']), $parsed['rows']);

        // Duplicates inside the file.
        $seen = ['code' => [], 'mobile' => [], 'email' => []];
        foreach ($rows as &$r) {
            if (! $r['data']) {
                continue;
            }
            $keys = [['code', strtolower($r['data']['employeeCode']), 'Employee ID'], ['mobile', $r['data']['mobile'], 'Mobile Number'], ['email', $r['data']['email'], 'Email']];
            foreach ($keys as [$k, $val, $label]) {
                if (isset($seen[$k][$val])) {
                    $r['errors'][] = ['field' => $label, 'message' => 'duplicate of row '.$seen[$k][$val].' in this file'];
                } else {
                    $seen[$k][$val] = $r['rowNumber'];
                }
            }
            if ($r['errors']) {
                $r['status'] = 'error';
            }
        }
        unset($r);

        // Existing records.
        $readyIdx = array_keys(array_filter($rows, fn ($r) => $r['data']));
        $existing = collect();
        if ($readyIdx) {
            $codes = array_map(fn ($i) => strtolower($rows[$i]['data']['employeeCode']), $readyIdx);
            $mobiles = array_map(fn ($i) => $rows[$i]['data']['mobile'], $readyIdx);
            $emails = array_map(fn ($i) => $rows[$i]['data']['email'], $readyIdx);
            $existing = Employee::where('company_id', $companyId)->where(function ($w) use ($codes, $mobiles, $emails) {
                $w->whereIn(DB::raw('lower(employee_code)'), $codes)->orWhereIn('mobile', $mobiles)->orWhereIn(DB::raw('lower(email)'), $emails);
            })->get(['employee_code', 'mobile', 'email']);
        }
        $byCode = $existing->keyBy(fn ($e) => strtolower($e->employee_code));
        foreach ($readyIdx as $i) {
            $r = &$rows[$i];
            $d = $r['data'];
            if ($byCode->has(strtolower($d['employeeCode']))) {
                if ($r['status'] !== 'error') {
                    $r['status'] = 'exists';
                    $r['errors'][] = ['field' => 'Employee ID', 'message' => 'already exists – skipped, existing record is not changed'];
                }
                unset($r);

                continue;
            }
            if ($o = $existing->first(fn ($e) => $e->mobile === $d['mobile'])) {
                $r['errors'][] = ['field' => 'Mobile Number', 'message' => "already registered to employee {$o->employee_code}"];
            }
            if ($o = $existing->first(fn ($e) => $e->email !== null && strtolower($e->email) === $d['email'])) {
                $r['errors'][] = ['field' => 'Email', 'message' => "already registered to employee {$o->employee_code}"];
            }
            if ($r['errors']) {
                $r['status'] = 'error';
            }
            unset($r);
        }

        $count = fn (string $s) => count(array_filter($rows, fn ($r) => $r['status'] === $s));
        $summary = ['totalRows' => count($rows), 'ready' => $count('ready'), 'existing' => $count('exists'), 'errors' => $count('error')];

        return ['parsed' => $parsed, 'rows' => $rows, 'summary' => $summary];
    }

    /** @param array{name:string,size:int,content:string}|null $upload @return array<string,mixed> */
    public function preview(AuthUser $actor, ?array $upload): array
    {
        $file = $this->assertFile($upload);
        ['parsed' => $parsed, 'rows' => $rows, 'summary' => $summary] = $this->analyse($actor->companyId, $file);
        $sha = hash('sha256', $file['content']);
        $now = CarbonImmutable::now('UTC');
        $job = ImportJob::create([
            'company_id' => $actor->companyId, 'entity' => self::ENTITY, 'file_name' => mb_substr($file['name'], 0, 200),
            'status' => 'PREVIEWED', 'dry_run' => true, 'total_rows' => $summary['totalRows'], 'success_rows' => $summary['ready'],
            'error_rows' => $summary['errors'],
            'mapping_json' => ['sha256' => $sha, 'columns' => $parsed['mapping'], 'unknownColumns' => $parsed['unknownColumns']],
            // Row numbers, field names and reasons only: no names, numbers or emails.
            'errorReport' => array_values(array_map(
                fn ($r) => ['row' => $r['rowNumber'], 'status' => $r['status'], 'errors' => array_map(fn ($e) => $e['field'].': '.$e['message'], $r['errors'])],
                array_filter($rows, fn ($r) => $r['errors']),
            )),
            'created_by' => $actor->id, 'started_at' => $now, 'finished_at' => $now,
        ]);
        Audit::log($actor->companyId, 'CREATE', 'ImportJob', $job->id, $actor->id, ['event' => 'employee_import_preview', 'sha256' => $sha] + $summary);

        return [
            'jobId' => $job->id, 'fileSha256' => $sha, 'summary' => $summary, 'columns' => $parsed['mapping'] ?: new \stdClass,
            'unknownColumns' => $parsed['unknownColumns'],
            'canImport' => $summary['errors'] === 0 && $summary['ready'] > 0,
            'rows' => array_map(fn ($r) => ['row' => $r['rowNumber'], 'employeeCode' => $r['employeeCode'], 'name' => $r['name'], 'status' => $r['status'], 'errors' => $r['errors']], $rows),
        ];
    }

    private function assertRecentBackup(): void
    {
        $file = config('employee_import.backup_status_file');
        if (! $file) {
            return; // development / no backup container: the admin's confirmation is required instead
        }
        $st = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($st)) {
            throw new ApiException(400, 'No completed backup found. Run a backup and try again.');
        }
        $age = (time() - (strtotime($st['finishedAt'] ?? '') ?: 0)) / 3600;
        if (empty($st['ok']) || ! ($age <= self::BACKUP_MAX_AGE_HOURS)) {
            throw new ApiException(400, 'The latest backup failed or is older than 24 hours. Run a successful backup first.');
        }
    }

    /** @param array{name:string,size:int,content:string}|null $upload @return array<string,mixed> */
    public function commit(AuthUser $actor, ?array $upload, string $jobId, bool $backupConfirmed): array
    {
        if (! $actor->hasRole('SUPER_ADMIN')) {
            throw new ApiException(403, 'Only the Super Admin can approve the final employee import.');
        }
        $file = $this->assertFile($upload);
        $job = ImportJob::where('id', $jobId)->where('company_id', $actor->companyId)->where('entity', self::ENTITY)->first();
        if (! $job) {
            throw new ApiException(404, 'Preview not found. Upload the file for preview first.');
        }
        if ($job->status !== 'PREVIEWED') {
            throw new ApiException(400, 'This preview was already used. Preview the file again.');
        }
        if (CarbonImmutable::now('UTC')->diffInSeconds(CarbonImmutable::instance($job->created_at), true) > self::PREVIEW_VALID_HOURS * 3600) {
            throw new ApiException(400, 'This preview has expired. Preview the file again.');
        }
        $sha = hash('sha256', $file['content']);
        if (($job->mapping_json['sha256'] ?? null) !== $sha) {
            throw new ApiException(400, 'The file differs from the previewed file. Preview this file first.');
        }
        if (! $backupConfirmed) {
            throw new ApiException(400, 'Confirm that a verified database backup was taken before importing.');
        }
        $this->assertRecentBackup();

        ['rows' => $rows, 'summary' => $summary] = $this->analyse($actor->companyId, $file);
        if ($summary['errors'] > 0) {
            throw new ApiException(400, "The file now has {$summary['errors']} row(s) with errors. Preview again and correct them.");
        }

        $job->status = 'RUNNING';
        $job->dry_run = false;
        $job->started_at = now('UTC');
        $job->save();

        $created = [];
        $failed = [];
        foreach (array_filter($rows, fn ($r) => $r['status'] === 'ready') as $r) {
            $d = $r['data'];
            // Random initial password nobody knows: employees sign in with email OTP (or an admin reset).
            $pw = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=').'aA1!';
            try {
                DB::transaction(function () use ($actor, $d, $pw) {
                    $emp = $this->employees->create($actor, [
                        'employeeCode' => $d['employeeCode'], 'firstName' => $d['firstName'], 'lastName' => $d['lastName'],
                        'email' => $d['email'], 'mobile' => $d['mobile'], 'joinedAt' => $d['joiningDate'],
                        'department' => $d['department'], 'designation' => $d['designation'], 'dateOfBirth' => $d['dateOfBirth'],
                        'gender' => $d['gender'], 'createLogin' => true, 'password' => $pw, 'confirmPassword' => $pw,
                    ]);
                    $this->payroll->upsertConfig($actor, $emp['id'], [
                        'grossMonthly' => $d['grossMonthly'], 'effectiveFrom' => $d['joiningDate'], 'allowances' => [], 'deductions' => [],
                    ]);
                });
                $created[] = $d['employeeCode'];
            } catch (\Throwable $e) {
                $failed[] = ['row' => $r['rowNumber'], 'reason' => mb_substr($e instanceof ApiException ? $e->getMessage() : 'failed', 0, 200)];
            }
        }
        $status = count($failed) === 0 ? 'COMPLETED' : (count($created) ? 'PARTIAL' : 'FAILED');
        $job->status = $status;
        $job->success_rows = count($created);
        $job->error_rows = count($failed);
        if ($failed) {
            $job->errorReport = $failed;
        }
        $job->finished_at = now('UTC');
        $job->save();
        Audit::log($actor->companyId, 'CREATE', 'ImportJob', $job->id, $actor->id, [
            'event' => 'employee_import_commit', 'sha256' => $sha, 'created' => count($created),
            'skippedExisting' => $summary['existing'], 'failed' => count($failed),
        ]);

        return ['jobId' => $job->id, 'status' => $status, 'created' => count($created), 'skippedExisting' => $summary['existing'], 'failed' => $failed];
    }

    /** @return array<int,array<string,mixed>> */
    public function listJobs(AuthUser $actor): array
    {
        return ImportJob::where('company_id', $actor->companyId)->where('entity', self::ENTITY)->orderByDesc('created_at')->limit(50)->get()
            ->map(function (ImportJob $j) {
                $a = $j->toApi();

                return array_intersect_key($a, array_flip(['id', 'fileName', 'status', 'totalRows', 'successRows', 'errorRows', 'createdBy', 'createdAt', 'finishedAt']));
            })->all();
    }
}
