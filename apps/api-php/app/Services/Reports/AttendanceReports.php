<?php

namespace App\Services\Reports;

use App\Exceptions\ApiException;
use App\Models\Employee;
use App\Services\Attendance\Tz;
use App\Services\Ledger\MonthLedger;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Attendance / payroll reports and the Super Admin "today" dashboard.
 *
 * Every figure comes from MonthLedger (or, for a generated run, from payroll_lines, which are built
 * from the ledger). Nothing here works out pay. Null money (no salary configured) stays null and is
 * printed as "—" by the exports.
 *
 * A report is ['kind','title','period','columns'=>[[key,label,type]],'rows','totals','notes','meta'];
 * column type is one of text | number | money | date.
 */
class AttendanceReports
{
    public const KINDS = ['daily', 'monthly', 'employee', 'present-absent', 'late-marks', 'half-days', 'leave', 'holidays',
        'overtime', 'payroll', 'deductions', 'annual', 'salary-slip', 'complete-payroll'];

    private const MAX_RANGE_DAYS = 366;

    public function __construct(private readonly MonthLedger $ledger) {}

    // ── shared lookups ─────────────────────────────────────────────────────────────────

    /** The month's payroll run with per-employee net, or null. */
    public function payrollRun(string $companyId, int $year, int $month): ?array
    {
        $run = DB::table('payroll_runs')->where('company_id', $companyId)->where('year', $year)->where('month', $month)->first();
        if (! $run) {
            return null;
        }
        $lines = DB::table('payroll_lines')->where('payroll_run_id', $run->id)->pluck('net_pay', 'employee_id')->all();

        return [
            'id' => $run->id, 'status' => $run->status,
            'generatedAt' => $run->generated_at ? Tz::iso(CarbonImmutable::parse($run->generated_at, 'UTC')) : null,
            'netTotal' => Money::toNumber(Money::sum(array_values($lines))),
            'lines' => array_map(fn ($v) => Money::toNumber($v), $lines),
        ];
    }

    /** @return array<int,array> ledgers for the month: one employee, or every active employee */
    public function ledgers(string $companyId, int $year, int $month, ?string $employeeId = null): array
    {
        if ($employeeId !== null) {
            $this->assertEmployee($companyId, $employeeId);

            return [$this->ledger->forEmployee($companyId, $employeeId, $year, $month)];
        }

        return $this->ledger->forCompany($companyId, $year, $month);
    }

    private function assertEmployee(string $companyId, string $employeeId): void
    {
        if (! Employee::where('company_id', $companyId)->where('id', $employeeId)->exists()) {
            throw new ApiException(404, 'Employee not found');
        }
    }

    // ── dashboard ──────────────────────────────────────────────────────────────────────

    /** GET attendance/dashboard/today */
    public function dashboard(string $companyId, ?string $date): array
    {
        $today = MonthLedger::todayKey();
        $date = $date ?: $today;
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            throw new ApiException(400, 'date must be YYYY-MM-DD');
        }
        $y = (int) substr($date, 0, 4);
        $m = (int) substr($date, 5, 2);
        $ledgers = $this->ledger->forCompany($companyId, $y, $m);
        $maps = DB::table('attendance_records')->where('company_id', $companyId)->where('date', $date)
            ->get(['employee_id', 'check_in_maps_url', 'check_out_maps_url'])->keyBy('employee_id');

        $c = ['present' => 0, 'absent' => 0, 'halfDay' => 0, 'late' => 0, 'onLeave' => 0, 'weeklyOff' => 0, 'holiday' => 0,
            'missingCheckouts' => 0, 'notCheckedInYet' => 0];
        $earnings = [];
        $rows = [];
        foreach ($ledgers as $l) {
            $d = $l['days'][(int) substr($date, 8, 2) - 1];
            $status = $d['status'];
            $label = $d['statusLabel'];
            if (! $d['counted']) {
                if ($d['source'] === 'future' && $date === $today && $d['expectedStatus'] === null) {
                    $status = 'NOT_CHECKED_IN';
                    $label = 'Not checked in yet';
                    $c['notCheckedInYet']++;
                } elseif ($d['source'] === 'future') {
                    $status = $d['expectedStatus'];
                    $label = $status ? MonthLedger::STATUS_LABELS[$status] ?? $status : 'Upcoming';
                } else {
                    $status = null;
                    $label = $d['source'] === 'before_joining' ? 'Not joined yet' : 'Exited';
                }
            }
            match ($status) {
                'P', 'L', 'WFH', 'OD' => $c['present']++,
                'A' => $c['absent']++,
                'HD' => $c['halfDay']++,
                'PL', 'ULOB' => $c['onLeave']++,
                'WO' => $c['weeklyOff']++,
                'PH', 'H' => $c['holiday']++,
                default => null,
            };
            $missing = ReportFormat::isMissingCheckout($d, $today);
            if ($missing) {
                $c['missingCheckouts']++;
            }
            if ($d['isLate'] && $d['lateNo'] !== null) {
                $c['late']++;
            }
            $earning = $d['counted'] ? $d['earning'] : null;
            if ($earning !== null) {
                $earnings[] = $earning;
            }
            $rec = $maps->get($l['employee']['id']);
            $rows[] = [
                'employeeId' => $l['employee']['id'], 'employeeCode' => $l['employee']['code'], 'name' => $l['employee']['name'],
                'department' => $l['employee']['department'],
                'status' => $status, 'statusLabel' => $label,
                'inTime' => ReportFormat::time($d['checkInAt']), 'outTime' => ReportFormat::time($d['checkOutAt']),
                'checkInAt' => $d['checkInAt'], 'checkOutAt' => $d['checkOutAt'],
                'isLate' => $d['isLate'] && $d['lateNo'] !== null, 'lateMinutes' => $d['lateMinutes'], 'lateNo' => $d['lateNo'],
                'lateConverted' => $d['lateConverted'],
                'missingCheckout' => $missing, 'workMinutes' => $d['workMinutes'], 'overtimeMinutes' => $d['overtimeMinutes'],
                'earning' => $earning,
                'checkInMapsUrl' => $rec?->check_in_maps_url, 'checkOutMapsUrl' => $rec?->check_out_maps_url,
            ];
        }

        return ['date' => $date, 'isToday' => $date === $today, 'totalEmployees' => count($ledgers)] + $c + [
            'todaysEarnings' => $earnings ? Money::toNumber(Money::sum($earnings)) : null,
            'employees' => $rows,
        ];
    }

    // ── reports ────────────────────────────────────────────────────────────────────────

    /** @param array{year?:?int,month?:?int,from?:?string,to?:?string,date?:?string,employeeId?:?string} $q */
    public function report(string $companyId, string $kind, array $q): array
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new ApiException(404, 'Unknown report: '.$kind);
        }
        $now = Tz::ist(CarbonImmutable::now('UTC'));
        $q['year'] ??= $now->year;
        $q['month'] ??= $now->month;
        if ($q['month'] < 1 || $q['month'] > 12 || $q['year'] < 2000 || $q['year'] > 2100) {
            throw new ApiException(400, 'year and month must be valid');
        }
        $q['employeeId'] = ($q['employeeId'] ?? null) ?: null;
        if ($q['employeeId']) {
            $this->assertEmployee($companyId, $q['employeeId']);
        }

        $r = match ($kind) {
            'daily' => $this->daily($companyId, $q),
            'monthly' => $this->monthly($companyId, $q),
            'employee' => $this->employeeMonth($companyId, $q),
            'present-absent' => $this->presentAbsent($companyId, $q),
            'late-marks' => $this->lateMarks($companyId, $q),
            'half-days' => $this->halfDays($companyId, $q),
            'leave' => $this->leave($companyId, $q),
            'holidays' => $this->holidays($companyId, $q),
            'overtime' => $this->overtime($companyId, $q),
            'payroll', 'complete-payroll' => $this->payroll($companyId, $q, $kind),
            'deductions' => $this->deductions($companyId, $q),
            'annual' => $this->annual($companyId, $q),
            'salary-slip' => $this->salarySlip($companyId, $q),
        };

        return ['kind' => $kind, 'company' => ReportFormat::companyName($companyId), 'generatedAt' => ReportFormat::generatedAt()]
            + $r + ['totals' => null, 'notes' => [], 'meta' => []];
    }

    private function monthPeriod(array $q): array
    {
        $from = sprintf('%04d-%02d-01', $q['year'], $q['month']);

        return ['from' => $from, 'to' => sprintf('%04d-%02d-%02d', $q['year'], $q['month'], Tz::daysInMonth($q['year'], $q['month'])),
            'year' => $q['year'], 'month' => $q['month'], 'label' => ReportFormat::monthLabel($q['year'], $q['month'])];
    }

    /** from/to when given (validated, ≤ 366 days), else the year/month. */
    private function rangePeriod(array $q): array
    {
        $from = $q['from'] ?? null;
        $to = $q['to'] ?? null;
        if (! $from && ! $to) {
            return $this->monthPeriod($q);
        }
        $from = $from ?: $to;
        $to = $to ?: $from;
        foreach ([$from, $to] as $d) {
            if (! is_string($d) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                throw new ApiException(400, 'from/to must be YYYY-MM-DD');
            }
        }
        if ($from > $to) {
            throw new ApiException(400, 'from must be on or before to');
        }
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) >= self::MAX_RANGE_DAYS) {
            throw new ApiException(400, 'Date range is limited to 366 days');
        }
        $label = $from === $to ? CarbonImmutable::parse($from)->format('d M Y')
            : CarbonImmutable::parse($from)->format('d M Y').' – '.CarbonImmutable::parse($to)->format('d M Y');

        return ['from' => $from, 'to' => $to, 'year' => (int) substr($from, 0, 4), 'month' => (int) substr($from, 5, 2), 'label' => $label];
    }

    /**
     * Ledger days inside [from, to] across months.
     * @return array<string, array{ledger: array, days: array<int,array>}> keyed by employee id (code order)
     */
    private function rangeDays(string $companyId, string $from, string $to, ?string $employeeId): array
    {
        $out = [];
        $cursor = CarbonImmutable::parse(substr($from, 0, 7).'-01', 'UTC');
        $end = CarbonImmutable::parse($to, 'UTC');
        while ($cursor->lessThanOrEqualTo($end)) {
            foreach ($this->ledgers($companyId, $cursor->year, $cursor->month, $employeeId) as $l) {
                $id = $l['employee']['id'];
                $out[$id] ??= ['ledger' => $l, 'days' => []];
                foreach ($l['days'] as $d) {
                    if ($d['date'] >= $from && $d['date'] <= $to) {
                        $out[$id]['days'][] = $d;
                    }
                }
            }
            $cursor = $cursor->addMonth();
        }

        return $out;
    }

    private static function col(string $key, string $label, string $type = 'text'): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type];
    }

    /** Sum of a money/number column over rows; null when every value is null. */
    private static function total(array $rows, string $key): int|float|null
    {
        $vals = array_values(array_filter(array_column($rows, $key), fn ($v) => $v !== null));

        return $vals === [] ? null : Money::toNumber(Money::sum($vals));
    }

    private static function totals(array $rows, array $keys): array
    {
        $t = [];
        foreach ($keys as $k) {
            $t[$k] = self::total($rows, $k);
        }

        return $t;
    }

    private function dayRow(array $l, array $d, string $today): array
    {
        return [
            'date' => $d['date'], 'day' => $d['dayName'],
            'employeeId' => $l['employee']['id'], 'employeeCode' => $l['employee']['code'], 'name' => $l['employee']['name'],
            'department' => $l['employee']['department'],
            'status' => $d['status'], 'statusLabel' => ReportFormat::dayStatusLabel($d), 'counted' => $d['counted'],
            'inTime' => ReportFormat::time($d['checkInAt']), 'outTime' => ReportFormat::outLabel($d, $today),
            'workingHours' => ReportFormat::minutes($d['workMinutes']), 'workMinutes' => $d['workMinutes'],
            'overtime' => $d['overtimeMinutes'] > 0 ? ReportFormat::minutes($d['overtimeMinutes']) : null,
            'overtimeMinutes' => $d['overtimeMinutes'],
            'late' => ReportFormat::lateLabel($d), 'isLate' => $d['isLate'] && $d['lateNo'] !== null,
            'lateMinutes' => $d['isLate'] ? $d['lateMinutes'] : null, 'lateNo' => $d['lateNo'], 'lateConverted' => $d['lateConverted'],
            'missingCheckout' => ReportFormat::isMissingCheckout($d, $today),
            'dayOff' => ReportFormat::dayOffLabel($d), 'paid' => $d['paid'],
            'earning' => $d['counted'] ? $d['earning'] : null,
        ];
    }

    private function daily(string $companyId, array $q): array
    {
        $date = ($q['date'] ?? null) ?: (($q['from'] ?? null) ?: MonthLedger::todayKey());
        $p = $this->rangePeriod(['from' => $date, 'to' => $date] + $q);
        $today = MonthLedger::todayKey();
        $rows = [];
        foreach ($this->rangeDays($companyId, $p['from'], $p['to'], $q['employeeId']) as $e) {
            foreach ($e['days'] as $d) {
                $rows[] = $this->dayRow($e['ledger'], $d, $today);
            }
        }

        return [
            'title' => 'Daily Attendance Report', 'period' => $p,
            'columns' => [self::col('employeeCode', 'Code'), self::col('name', 'Employee'), self::col('department', 'Department'),
                self::col('statusLabel', 'Status'), self::col('inTime', 'In'), self::col('outTime', 'Out'),
                self::col('workingHours', 'Working hours'), self::col('overtime', 'Overtime'), self::col('late', 'Late'),
                self::col('lateMinutes', 'Late (min)', 'number'), self::col('dayOff', 'Holiday / Weekly off'),
                self::col('earning', 'Day earning', 'money')],
            'rows' => $rows, 'totals' => self::totals($rows, ['earning']),
        ];
    }

    private function monthly(string $companyId, array $q): array
    {
        $rows = [];
        foreach ($this->ledgers($companyId, $q['year'], $q['month'], $q['employeeId']) as $l) {
            $c = $l['counts'];
            $rows[] = [
                'employeeId' => $l['employee']['id'], 'employeeCode' => $l['employee']['code'], 'name' => $l['employee']['name'],
                'department' => $l['employee']['department'], 'grossMonthly' => $l['grossMonthly'],
                'present' => $c['present'], 'late' => $c['late'], 'halfDays' => $c['halfDays'], 'lateHalfDays' => $c['lateHalfDays'],
                'absent' => $c['absent'], 'paidLeave' => $c['paidLeave'], 'ulob' => $c['ulob'], 'ulobPenaltyDays' => $c['ulobPenaltyDays'],
                'paidHolidays' => $c['paidHolidays'], 'unpaidHolidays' => $c['unpaidHolidays'],
                'paidWeeklyOffs' => $c['paidWeeklyOffs'], 'unpaidWeeklyOffs' => $c['unpaidWeeklyOffs'],
                'paidDays' => $l['paidDays'], 'monthlyEarnings' => $l['earnings']['base'] ?? null,
                'incentive' => $l['earnings']['incentive'] ?? null, 'totalEarnings' => $l['totalEarnings'],
            ];
        }
        $n = fn ($k, $label) => self::col($k, $label, 'number');

        return [
            'title' => 'Monthly Attendance Report', 'period' => $this->monthPeriod($q),
            'columns' => [self::col('employeeCode', 'Code'), self::col('name', 'Employee'), self::col('grossMonthly', 'Monthly gross', 'money'),
                $n('present', 'Present'), $n('late', 'Late marks'), $n('halfDays', 'Half days'), $n('lateHalfDays', 'Late HD'),
                $n('absent', 'Absent'), $n('paidLeave', 'PL'), $n('ulob', 'ULOB'), $n('ulobPenaltyDays', 'ULOB penalty'),
                $n('paidHolidays', 'Paid hol.'), $n('unpaidHolidays', 'Unpaid hol.'), $n('paidWeeklyOffs', 'Paid WO'),
                $n('unpaidWeeklyOffs', 'Unpaid WO'), $n('paidDays', 'Paid days'), self::col('monthlyEarnings', 'Monthly earnings', 'money'),
                self::col('incentive', 'Incentive', 'money'), self::col('totalEarnings', 'Total earnings', 'money')],
            'rows' => $rows,
            'totals' => self::totals($rows, ['grossMonthly', 'present', 'late', 'halfDays', 'lateHalfDays', 'absent', 'paidLeave', 'ulob',
                'ulobPenaltyDays', 'paidHolidays', 'unpaidHolidays', 'paidWeeklyOffs', 'unpaidWeeklyOffs', 'paidDays', 'monthlyEarnings',
                'incentive', 'totalEarnings']),
        ];
    }

    private function employeeMonth(string $companyId, array $q): array
    {
        if (! $q['employeeId']) {
            throw new ApiException(400, 'employeeId is required');
        }
        $p = ($q['from'] ?? null) || ($q['to'] ?? null) ? $this->rangePeriod($q) : $this->monthPeriod($q);
        $today = MonthLedger::todayKey();
        $e = $this->rangeDays($companyId, $p['from'], $p['to'], $q['employeeId'])[$q['employeeId']];
        $l = $e['ledger'];
        $rows = array_map(fn ($d) => $this->dayRow($l, $d, $today), $e['days']);

        $monthLedger = $this->ledger->forEmployee($companyId, $q['employeeId'], $q['year'], $q['month']);

        return [
            'title' => 'Employee Attendance Report — '.$l['employee']['name'].' ('.$l['employee']['code'].')', 'period' => $p,
            'columns' => [self::col('date', 'Date', 'date'), self::col('day', 'Day'), self::col('statusLabel', 'Status'),
                self::col('late', 'Late'), self::col('inTime', 'In'), self::col('outTime', 'Out'), self::col('workingHours', 'Working hours'),
                self::col('overtime', 'Overtime'), self::col('dayOff', 'Holiday / Weekly off'), self::col('earning', 'Day earning', 'money')],
            'rows' => $rows, 'totals' => self::totals($rows, ['earning']),
            'meta' => ['employee' => $l['employee'], 'month' => [
                'year' => $q['year'], 'month' => $q['month'], 'grossMonthly' => $monthLedger['grossMonthly'],
                'dailySalary' => $monthLedger['dailySalary'], 'paidDays' => $monthLedger['paidDays'], 'counts' => $monthLedger['counts'],
                'totalEarnings' => $monthLedger['totalEarnings'], 'totalDeductions' => $monthLedger['totalDeductions'],
                'netPayable' => $monthLedger['netPayable'],
            ]],
        ];
    }

    private function presentAbsent(string $companyId, array $q): array
    {
        $p = $this->rangePeriod($q);
        $rows = [];
        foreach ($this->rangeDays($companyId, $p['from'], $p['to'], $q['employeeId']) as $e) {
            $c = ['present' => 0, 'late' => 0, 'halfDays' => 0, 'absent' => 0, 'paidLeave' => 0, 'ulob' => 0, 'weeklyOffs' => 0,
                'holidays' => 0, 'notCounted' => 0];
            foreach ($e['days'] as $d) {
                if (! $d['counted']) {
                    $c['notCounted']++;

                    continue;
                }
                match ($d['status']) {
                    'P', 'L', 'WFH', 'OD' => $c['present']++, 'HD' => $c['halfDays']++, 'A' => $c['absent']++,
                    'PL' => $c['paidLeave']++, 'ULOB' => $c['ulob']++, 'WO' => $c['weeklyOffs']++, default => $c['holidays']++,
                };
                if ($d['isLate'] && $d['lateNo'] !== null) {
                    $c['late']++;
                }
            }
            $l = $e['ledger'];
            $rows[] = ['employeeId' => $l['employee']['id'], 'employeeCode' => $l['employee']['code'], 'name' => $l['employee']['name'],
                'department' => $l['employee']['department']] + $c;
        }
        $n = fn ($k, $label) => self::col($k, $label, 'number');
        $keys = ['present', 'late', 'halfDays', 'absent', 'paidLeave', 'ulob', 'weeklyOffs', 'holidays', 'notCounted'];

        return [
            'title' => 'Present / Absent Report', 'period' => $p,
            'columns' => [self::col('employeeCode', 'Code'), self::col('name', 'Employee'), self::col('department', 'Department'),
                $n('present', 'Present'), $n('late', 'of which late'), $n('halfDays', 'Half days'), $n('absent', 'Absent'),
                $n('paidLeave', 'Paid leave'), $n('ulob', 'ULOB'), $n('weeklyOffs', 'Weekly offs'), $n('holidays', 'Holidays'),
                $n('notCounted', 'Not counted')],
            'rows' => $rows, 'totals' => self::totals($rows, $keys),
            'notes' => ['"Not counted" = days not yet happened, before joining or after exit.'],
        ];
    }

    private function filteredDays(string $companyId, array $q, callable $keep): array
    {
        $p = $this->rangePeriod($q);
        $today = MonthLedger::todayKey();
        $rows = [];
        foreach ($this->rangeDays($companyId, $p['from'], $p['to'], $q['employeeId']) as $e) {
            foreach ($e['days'] as $d) {
                if ($d['counted'] && $keep($d)) {
                    $rows[] = $this->dayRow($e['ledger'], $d, $today);
                }
            }
        }
        usort($rows, fn ($a, $b) => [$a['date'], $a['employeeCode']] <=> [$b['date'], $b['employeeCode']]);

        return [$p, $rows];
    }

    private function lateMarks(string $companyId, array $q): array
    {
        [$p, $rows] = $this->filteredDays($companyId, $q, fn ($d) => $d['isLate'] && $d['lateNo'] !== null);
        foreach ($rows as &$r) {
            $r['convertedToHalfDay'] = $r['lateConverted'] ? 'Yes' : 'No';
        }
        unset($r);

        return [
            'title' => 'Late Marks Report', 'period' => $p,
            'columns' => [self::col('date', 'Date', 'date'), self::col('employeeCode', 'Code'), self::col('name', 'Employee'),
                self::col('inTime', 'In'), self::col('lateMinutes', 'Late (min)', 'number'), self::col('lateNo', 'Late no. (month)', 'number'),
                self::col('convertedToHalfDay', 'Converted to half day'), self::col('statusLabel', 'Final status'),
                self::col('earning', 'Day earning', 'money')],
            'rows' => $rows, 'totals' => self::totals($rows, ['lateMinutes', 'earning']),
            'notes' => ['Every 3rd, 6th, 9th… late mark in a calendar month becomes a half day (50%). The count resets monthly.'],
            'meta' => ['count' => count($rows), 'converted' => count(array_filter($rows, fn ($r) => $r['lateConverted']))],
        ];
    }

    private function halfDays(string $companyId, array $q): array
    {
        [$p, $rows] = $this->filteredDays($companyId, $q, fn ($d) => $d['status'] === 'HD');
        foreach ($rows as &$r) {
            $r['halfDayType'] = $r['lateConverted'] ? 'Late-mark conversion' : 'Normal';
        }
        unset($r);

        return [
            'title' => 'Half Day Report', 'period' => $p,
            'columns' => [self::col('date', 'Date', 'date'), self::col('employeeCode', 'Code'), self::col('name', 'Employee'),
                self::col('halfDayType', 'Type'), self::col('late', 'Late'), self::col('inTime', 'In'), self::col('outTime', 'Out'),
                self::col('workingHours', 'Working hours'), self::col('earning', 'Day earning', 'money')],
            'rows' => $rows, 'totals' => self::totals($rows, ['earning']),
            'meta' => ['count' => count($rows), 'lateConverted' => count(array_filter($rows, fn ($r) => $r['lateConverted'])),
                'normal' => count(array_filter($rows, fn ($r) => ! $r['lateConverted']))],
        ];
    }

    private function leave(string $companyId, array $q): array
    {
        $p = $this->rangePeriod($q);
        $apps = DB::table('leave_applications as a')
            ->join('leave_types as t', 't.id', '=', 'a.leave_type_id')
            ->join('employees as e', 'e.id', '=', 'a.employee_id')
            ->where('a.company_id', $companyId)->whereIn('a.status', ['APPROVED', 'PENDING'])
            ->where('a.from_date', '<=', $p['to'])->where('a.to_date', '>=', $p['from'])
            ->when($q['employeeId'], fn ($w) => $w->where('a.employee_id', $q['employeeId']))
            ->orderBy('a.from_date')->orderBy('e.employee_code')
            ->get(['a.id', 'a.employee_id', 'e.employee_code', 'e.first_name', 'e.last_name', 't.name as type_name', 't.code as type_code',
                't.is_paid', 'a.from_date', 'a.to_date', 'a.days', 'a.is_half_day', 'a.status', 'a.reason']);
        $rows = $apps->map(function ($a) {
            // Same paid/unpaid classification the ledger applies to approved leave days.
            $paid = (bool) $a->is_paid && ! in_array(strtoupper((string) $a->type_code), ['ULOB', 'LWP'], true);

            return [
                'id' => $a->id, 'employeeId' => $a->employee_id, 'employeeCode' => $a->employee_code,
                'name' => trim($a->first_name.' '.($a->last_name ?? '')), 'leaveType' => $a->type_name, 'leaveCode' => $a->type_code,
                'paid' => $paid, 'paidLabel' => $paid ? 'Paid' : 'Unpaid',
                'from' => substr((string) $a->from_date, 0, 10), 'to' => substr((string) $a->to_date, 0, 10),
                'days' => (float) $a->days, 'halfDay' => (bool) $a->is_half_day, 'status' => $a->status, 'reason' => $a->reason,
            ];
        })->all();

        return [
            'title' => 'Leave Report', 'period' => $p,
            'columns' => [self::col('employeeCode', 'Code'), self::col('name', 'Employee'), self::col('leaveType', 'Leave type'),
                self::col('paidLabel', 'Paid / Unpaid'), self::col('from', 'From', 'date'), self::col('to', 'To', 'date'),
                self::col('days', 'Days', 'number'), self::col('status', 'Status'), self::col('reason', 'Reason')],
            'rows' => $rows, 'totals' => self::totals($rows, ['days']),
            'notes' => ['Approved and pending applications that overlap the period.'],
        ];
    }

    private function holidays(string $companyId, array $q): array
    {
        $rows = [];
        foreach ($this->ledger->calendar($companyId, $q['year'], $q['month']) as $d) {
            if ($d['status'] === null) {
                continue;
            }
            $rows[] = ['date' => $d['date'], 'day' => $d['dayName'], 'name' => $d['name'] ?: MonthLedger::STATUS_LABELS[$d['status']],
                'type' => match (true) { $d['status'] === 'WO' => 'Weekly Off', $d['status'] === 'HD' => 'Half Day', default => 'Holiday' },
                'holidayType' => $d['type'], 'status' => $d['status'], 'paid' => $d['paid'], 'paidLabel' => $d['paid'] ? 'Paid' : 'Unpaid'];
        }

        return [
            'title' => 'Holidays & Weekly Offs', 'period' => $this->monthPeriod($q),
            'columns' => [self::col('date', 'Date', 'date'), self::col('day', 'Day'), self::col('name', 'Name'), self::col('type', 'Type'),
                self::col('paidLabel', 'Paid / Unpaid')],
            'rows' => $rows,
            'meta' => ['paid' => count(array_filter($rows, fn ($r) => $r['paid'])), 'unpaid' => count(array_filter($rows, fn ($r) => ! $r['paid']))],
        ];
    }

    private function overtime(string $companyId, array $q): array
    {
        [$p, $rows] = $this->filteredDays($companyId, $q, fn ($d) => $d['overtimeMinutes'] > 0);
        $total = array_sum(array_column($rows, 'overtimeMinutes'));

        return [
            'title' => 'Overtime Report', 'period' => $p,
            'columns' => [self::col('date', 'Date', 'date'), self::col('employeeCode', 'Code'), self::col('name', 'Employee'),
                self::col('inTime', 'In'), self::col('outTime', 'Out'), self::col('workingHours', 'Working hours'),
                self::col('overtime', 'Overtime'), self::col('overtimeMinutes', 'Overtime (min)', 'number')],
            'rows' => $rows, 'totals' => ['overtimeMinutes' => $rows ? $total : null],
            'notes' => ['Overtime is shown only, not paid (no overtime rate is configured).'],
            'meta' => ['totalOvertime' => ReportFormat::minutes($total)],
        ];
    }

    private function payroll(string $companyId, array $q, string $kind): array
    {
        $run = $this->payrollRun($companyId, $q['year'], $q['month']);
        $rows = [];
        foreach ($this->ledgers($companyId, $q['year'], $q['month'], $q['employeeId']) as $l) {
            $d = $l['deductions'];
            $rows[] = [
                'employeeId' => $l['employee']['id'], 'employeeCode' => $l['employee']['code'], 'name' => $l['employee']['name'],
                'department' => $l['employee']['department'], 'grossMonthly' => $l['grossMonthly'], 'paidDays' => $l['paidDays'],
                'monthlyEarnings' => $l['earnings']['base'] ?? null, 'incentive' => $l['earnings']['incentive'] ?? null,
                'incentiveEligible' => $l['netPayable'] === null ? null : $l['incentive']['eligible'],
                'otherEarnings' => $l['earnings'] === null ? null : Money::toNumber(Money::sumBy($l['earnings']['extra'], fn ($x) => $x['amount'])),
                'totalEarnings' => $l['totalEarnings'],
                'pf' => $d['pf'] ?? null, 'tds' => $d['tds'] ?? null, 'esd' => $d['esd'] ?? null, 'esi' => $d['esi'] ?? null,
                'pt' => $d['pt'] ?? null, 'otherDeductions' => $d['otherTotal'] ?? null,
                'totalDeductions' => $l['totalDeductions'], 'netPayable' => $l['netPayable'],
                'runNetPay' => $run ? ($run['lines'][$l['employee']['id']] ?? null) : null,
            ];
        }
        $money = ['grossMonthly', 'monthlyEarnings', 'incentive', 'otherEarnings', 'totalEarnings', 'pf', 'tds', 'esd', 'esi', 'pt',
            'otherDeductions', 'totalDeductions', 'netPayable'];
        $labels = ['grossMonthly' => 'Monthly gross', 'monthlyEarnings' => 'Monthly earnings', 'incentive' => 'Incentive',
            'otherEarnings' => 'Other earnings', 'totalEarnings' => 'Total earnings', 'pf' => 'PF', 'tds' => 'TDS', 'esd' => 'Security deposit',
            'esi' => 'ESI', 'pt' => 'PT', 'otherDeductions' => 'Other ded.', 'totalDeductions' => 'Total deductions', 'netPayable' => 'Net payable'];
        $cols = [self::col('employeeCode', 'Code'), self::col('name', 'Employee'), self::col('paidDays', 'Paid days', 'number')];
        foreach ($money as $k) {
            $cols[] = self::col($k, $labels[$k], 'money');
        }
        if ($run) {
            $money[] = 'runNetPay';
            $cols[] = self::col('runNetPay', 'Payroll run net', 'money');
        }
        $totals = self::totals($rows, $money);
        $runInfo = $run ? ['id' => $run['id'], 'status' => $run['status'], 'generatedAt' => $run['generatedAt'], 'netTotal' => $run['netTotal'],
            'matchesLedger' => $q['employeeId'] ? null : Money::round2($run['netTotal'])->isEqualTo(Money::round2($totals['netPayable'] ?? 0))] : null;

        return [
            'title' => $kind === 'complete-payroll' ? 'Complete Payroll (Attendance & Payroll Register)' : 'Payroll Report',
            'period' => $this->monthPeriod($q), 'columns' => $cols, 'rows' => $rows, 'totals' => $totals,
            'notes' => array_values(array_filter([
                $run ? "Payroll run: {$run['status']}" : 'No payroll run generated for this month — figures are provisional (from attendance).',
                $kind === 'complete-payroll' ? 'The Excel export is the full workbook: per-employee day-wise register, salary calculation and summary.' : null,
            ])),
            'meta' => ['run' => $runInfo],
        ];
    }

    private function deductions(string $companyId, array $q): array
    {
        $rows = [];
        foreach ($this->ledgers($companyId, $q['year'], $q['month'], $q['employeeId']) as $l) {
            $d = $l['deductions'];
            $rows[] = [
                'employeeId' => $l['employee']['id'], 'employeeCode' => $l['employee']['code'], 'name' => $l['employee']['name'],
                'pf' => $d['pf'] ?? null, 'tds' => $d['tds'] ?? null, 'tdsBasis' => $d['tdsBasis'] ?? null, 'esd' => $d['esd'] ?? null,
                'esi' => $d['esi'] ?? null, 'pt' => $d['pt'] ?? null, 'otherDeductions' => $d['otherTotal'] ?? null,
                'otherItems' => $d ? (implode(', ', array_map(fn ($o) => $o['name'].' '.number_format($o['amount'], 2), $d['other'])) ?: null) : null,
                'totalDeductions' => $l['totalDeductions'],
            ];
        }
        $m = fn ($k, $label) => self::col($k, $label, 'money');

        return [
            'title' => 'Deductions Report', 'period' => $this->monthPeriod($q),
            'columns' => [self::col('employeeCode', 'Code'), self::col('name', 'Employee'), $m('pf', 'PF'), $m('tds', 'TDS'),
                self::col('tdsBasis', 'TDS basis'), $m('esd', 'Security deposit'), $m('esi', 'ESI'), $m('pt', 'PT'),
                $m('otherDeductions', 'Other'), self::col('otherItems', 'Other items'), $m('totalDeductions', 'Total deductions')],
            'rows' => $rows, 'totals' => self::totals($rows, ['pf', 'tds', 'esd', 'esi', 'pt', 'otherDeductions', 'totalDeductions']),
        ];
    }

    private function annual(string $companyId, array $q): array
    {
        $year = $q['year'];
        $today = MonthLedger::todayKey();
        $rows = [];
        $byEmp = [];
        for ($m = 1; $m <= 12; $m++) {
            if (sprintf('%04d-%02d-01', $year, $m) > $today) {
                break; // months that have not started have nothing to report
            }
            foreach ($this->ledgers($companyId, $year, $m, $q['employeeId']) as $l) {
                $c = $l['counts'];
                $byEmp[$l['employee']['code'].'|'.$l['employee']['id']][] = [
                    'employeeId' => $l['employee']['id'], 'employeeCode' => $l['employee']['code'], 'name' => $l['employee']['name'],
                    'month' => $m, 'monthLabel' => ReportFormat::MONTHS[$m],
                    'paidDays' => $c['countedDays'] > 0 ? $l['paidDays'] : null,
                    'present' => $c['present'], 'absent' => $c['absent'], 'halfDays' => $c['halfDays'], 'late' => $c['late'],
                    'paidLeave' => $c['paidLeave'], 'ulob' => $c['ulob'],
                    // A month with no counted day (not joined yet / left) has no pay to show.
                    'netPayable' => $c['countedDays'] > 0 ? $l['netPayable'] : null,
                ];
            }
        }
        ksort($byEmp);
        foreach ($byEmp as $list) {
            array_push($rows, ...$list);
        }
        $n = fn ($k, $label) => self::col($k, $label, 'number');

        return [
            'title' => 'Annual Attendance & Pay Report', 'period' => ['from' => "{$year}-01-01", 'to' => "{$year}-12-31", 'year' => $year,
                'month' => null, 'label' => (string) $year],
            'columns' => [self::col('employeeCode', 'Code'), self::col('name', 'Employee'), self::col('monthLabel', 'Month'),
                $n('paidDays', 'Paid days'), $n('present', 'P'), $n('absent', 'A'), $n('halfDays', 'HD'), $n('late', 'L (late)'),
                $n('paidLeave', 'PL'), $n('ulob', 'ULOB'), self::col('netPayable', 'Net payable', 'money')],
            'rows' => $rows,
            'totals' => self::totals($rows, ['paidDays', 'present', 'absent', 'halfDays', 'late', 'paidLeave', 'ulob', 'netPayable']),
            'notes' => ['Net payable is from the month ledger (equals the payroll run when one is generated). Months not yet started are omitted.'],
        ];
    }

    private function salarySlip(string $companyId, array $q): array
    {
        if (! $q['employeeId']) {
            throw new ApiException(400, 'employeeId is required');
        }
        $l = $this->ledger->forEmployee($companyId, $q['employeeId'], $q['year'], $q['month']);
        $run = $this->payrollRun($companyId, $q['year'], $q['month']);
        $line = $run ? DB::table('payroll_lines')->where('payroll_run_id', $run['id'])->where('employee_id', $q['employeeId'])->first() : null;

        $slip = [
            'employee' => $l['employee'],
            'calendarDays' => $l['calendarDays'], 'paidDays' => $l['paidDays'], 'grossMonthly' => $l['grossMonthly'],
            'dailySalary' => $l['dailySalary'], 'counts' => $l['counts'], 'incentive' => $l['incentive'],
        ];
        if ($line) {
            $items = fn ($j) => array_map(fn ($i) => ['code' => $i['code'] ?? null, 'name' => $i['name'] ?? '', 'amount' => Money::toNumber($i['amount'] ?? 0)],
                is_array($j) ? $j : (json_decode((string) $j, true) ?: []));
            $slip += [
                'source' => 'payroll_run', 'provisional' => false, 'runStatus' => $run['status'],
                'earnings' => $items($line->earnings_json), 'deductions' => $items($line->deductions_json),
                'totalEarnings' => Money::toNumber($line->gross_earnings), 'totalDeductions' => Money::toNumber($line->total_deductions),
                'netPayable' => Money::toNumber($line->net_pay), 'paidAt' => $line->paid_at,
            ];
        } else {
            $earn = [];
            $ded = [];
            if ($l['netPayable'] !== null) {
                $earn[] = ['code' => 'EARNINGS', 'name' => "Monthly earnings ({$l['paidDays']} of {$l['calendarDays']} days)", 'amount' => $l['earnings']['base']];
                if ($l['earnings']['incentive'] > 0) {
                    $earn[] = ['code' => 'INCENTIVE', 'name' => 'Attendance incentive', 'amount' => $l['earnings']['incentive']];
                }
                foreach ($l['earnings']['extra'] as $x) {
                    $earn[] = ['code' => $x['code'], 'name' => $x['name'], 'amount' => $x['amount']];
                }
                $d = $l['deductions'];
                foreach ([['PF', 'Provident Fund', $d['pf']], ['TDS', 'TDS ('.$d['tdsBasis'].')', $d['tds']], ['ESD', 'Security Deposit', $d['esd']],
                    ['ESI', 'ESI', $d['esi']], ['PT', 'Professional Tax', $d['pt']]] as [$c, $n, $a]) {
                    if ($a > 0) {
                        $ded[] = ['code' => $c, 'name' => $n, 'amount' => $a];
                    }
                }
                foreach ($d['other'] as $o) {
                    $ded[] = $o;
                }
            }
            $slip += [
                'source' => 'ledger', 'provisional' => true, 'runStatus' => $run['status'] ?? null,
                'earnings' => $earn, 'deductions' => $ded, 'totalEarnings' => $l['totalEarnings'],
                'totalDeductions' => $l['totalDeductions'], 'netPayable' => $l['netPayable'], 'paidAt' => null,
            ];
        }

        $rows = array_merge(
            array_map(fn ($i) => ['section' => 'Earnings', 'name' => $i['name'], 'amount' => $i['amount']], $slip['earnings']),
            [['section' => 'Earnings', 'name' => 'Total earnings', 'amount' => $slip['totalEarnings']]],
            array_map(fn ($i) => ['section' => 'Deductions', 'name' => $i['name'], 'amount' => $i['amount']], $slip['deductions']),
            [['section' => 'Deductions', 'name' => 'Total deductions', 'amount' => $slip['totalDeductions']]],
            [['section' => 'Net', 'name' => 'Net payable', 'amount' => $slip['netPayable']]],
        );

        return [
            'title' => ($slip['provisional'] ? 'PROVISIONAL ' : '').'Salary Slip — '.$l['employee']['name'], 'period' => $this->monthPeriod($q),
            'columns' => [self::col('section', 'Section'), self::col('name', 'Item'), self::col('amount', 'Amount', 'money')],
            'rows' => $rows,
            'notes' => array_values(array_filter([
                $slip['provisional'] ? 'PROVISIONAL — no payroll line generated for this month; figures are from attendance and may change.' : null,
                $l['netPayable'] === null && ! $line ? 'No salary configured for this employee.' : null,
            ])),
            'slip' => $slip,
        ];
    }
}
