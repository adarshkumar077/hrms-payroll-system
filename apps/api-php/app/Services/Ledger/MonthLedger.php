<?php

namespace App\Services\Ledger;

use App\Models\Employee;
use App\Services\Attendance\AttendanceCalendar;
use App\Services\Attendance\Tz;
use App\Services\Payroll\Js;
use App\Services\Payroll\PayrollCalculator;
use App\Services\Payroll\Statutory\StatutoryRulesService;
use App\Support\Money;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * THE single attendance → pay calculation (docs/ATTENDANCE-PAYROLL-RULES.md).
 *
 * Daily earnings, dashboards, the payroll run, the monthly Excel, reports and payslips all read
 * from here, so their totals always agree. Read-only: it never writes attendance rows.
 */
class MonthLedger
{
    /** Pay fraction per resolved status (WO / PH / H depend on the paid flag). */
    private const FULL = ['P', 'L', 'WFH', 'OD', 'PL'];

    public const STATUS_LABELS = [
        'P' => 'Present', 'L' => 'Present (Late)', 'WFH' => 'Work From Home', 'OD' => 'On Duty',
        'HD' => 'Half Day', 'PL' => 'Paid Leave', 'ULOB' => 'Unpaid Leave (ULOB)', 'A' => 'Absent',
        'WO' => 'Weekly Off', 'PH' => 'Holiday', 'H' => 'Holiday',
    ];

    private const DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /** Today's date key on the company clock; overridable in tests. */
    public static ?string $todayOverride = null;

    public static function todayKey(): string
    {
        return self::$todayOverride ?? Tz::ist(CarbonImmutable::now('UTC'))->format('Y-m-d');
    }

    /** @return array<int, array> one ledger per active employee (or the given ids), ordered by code */
    public function forCompany(string $companyId, int $year, int $month, ?array $employeeIds = null): array
    {
        $q = Employee::where('company_id', $companyId);
        $employeeIds !== null ? $q->whereIn('id', $employeeIds) : $q->where('is_active', true);
        $ctx = $this->companyContext($companyId, $year, $month);

        return $q->orderBy('employee_code')->get()
            ->map(fn (Employee $e) => $this->build($e, $year, $month, $ctx))->all();
    }

    public function forEmployee(string $companyId, string $employeeId, int $year, int $month): array
    {
        $emp = Employee::where('company_id', $companyId)->where('id', $employeeId)->firstOrFail();

        return $this->build($emp, $year, $month, $this->companyContext($companyId, $year, $month));
    }

    /**
     * Company calendar for a month (weekly offs + holidays) as the ledger resolves it.
     * @return array<int, array{date:string,dayName:string,status:?string,name:?string,type:?string,paid:bool}>
     */
    public function calendar(string $companyId, int $year, int $month): array
    {
        $ctx = $this->companyContext($companyId, $year, $month);
        $out = [];
        for ($d = 1; $d <= $ctx['days']; $d++) {
            $key = sprintf('%04d-%02d-%02d', $year, $month, $d);
            $dow = (int) CarbonImmutable::create($year, $month, $d, 0, 0, 0, 'UTC')->dayOfWeek;
            $cal = AttendanceCalendar::resolveCalendarDay([
                'dateKey' => $key, 'utcDay' => $dow, 'holiday' => $ctx['holidayByDate'][$key] ?? null,
                'lastSaturday' => $ctx['lastSaturday'], 'hasCheckIn' => false,
            ]);
            $out[] = ['date' => $key, 'dayName' => self::DAY_NAMES[$dow], 'status' => $cal['autoStatus'],
                'name' => $cal['holidayName'], 'type' => $cal['holidayType'] ?? null, 'paid' => (bool) $cal['paid']];
        }

        return $out;
    }

    // ── company-wide inputs (settings + calendar), loaded once per month ────────────────

    private function companyContext(string $companyId, int $year, int $month): array
    {
        $s = fn (string $k, mixed $fb) => Settings::get($companyId, $k) ?? $fb;
        $from = sprintf('%04d-%02d-01', $year, $month);
        $days = Tz::daysInMonth($year, $month);
        $to = sprintf('%04d-%02d-%02d', $year, $month, $days);

        $holidayRows = DB::table('holidays')->where('company_id', $companyId)
            ->where(fn ($q) => $q->whereBetween('date', [$from, $to])->orWhere('repeat_yearly', true))
            ->orderBy('date')->get();
        $calendarHolidays = AttendanceCalendar::holidaysForMonth($holidayRows->map(fn ($h) => [
            'id' => $h->id, 'name' => $h->name, 'date' => substr((string) $h->date, 0, 10), 'type' => $h->type,
            'isPaid' => (bool) $h->is_paid, 'systemTag' => $h->system_tag, 'dayStatus' => $h->day_status,
            'repeatYearly' => (bool) $h->repeat_yearly,
        ])->all(), $year, $month);
        $holidayByDate = [];
        foreach ($calendarHolidays as $h) {
            $holidayByDate[AttendanceCalendar::toDateKey($h['date'])] = $h;
        }

        $rules = null;
        try {
            $rules = app(StatutoryRulesService::class)->getRulesForMonth($companyId, $year, $month)['rules'];
        } catch (\Throwable) {
            $rules = null;
        }

        return [
            'companyId' => $companyId, 'year' => $year, 'month' => $month, 'from' => $from, 'to' => $to,
            'days' => $days, 'today' => self::todayKey(),
            'holidayByDate' => $holidayByDate,
            'lastSaturday' => AttendanceCalendar::resolveLastSaturdayOff($year, $month, $calendarHolidays),
            'lateToHalf' => max(1, (int) Js::number($s('attendance.late_marks_to_half_day', 3))),
            'ulobWindowMonths' => max(1, (int) Js::number($s('attendance.ulob_window_months', 6))),
            'ulobWarnAt' => max(1, (int) Js::number($s('attendance.ulob_warning_at', 3))),
            'ulobPenaltyFrom' => max(1, (int) Js::number($s('attendance.ulob_penalty_from', 4))),
            'ulobPenaltyDays' => Js::number($s('attendance.ulob_penalty_extra_days', 1)),
            'incentive' => [
                'enabled' => Js::truthy($s('incentive.enabled', true)),
                'amount' => Js::number($s('incentive.amount', 0)),
                'maxLateMarks' => Js::number($s('incentive.max_late_marks', 2)),
                'requireNoHalfDay' => Js::truthy($s('incentive.require_no_half_day', true)),
                'requireNoAbsent' => Js::truthy($s('incentive.require_no_absent', true)),
                'requireNoUlob' => Js::truthy($s('incentive.require_no_ulob', true)),
            ],
            'pfFixed' => Js::number($s('payroll.pf_fixed_amount', 3600)),
            'tdsPercent' => Js::number($s('payroll.tds_percent', 1)),
            'tdsBase' => $s('payroll.tds_base', 'earnings') === 'gross' ? 'gross' : 'earnings',
            'statutoryRules' => $rules,
        ];
    }

    // ── one employee-month ──────────────────────────────────────────────────────────────

    private function build(Employee $emp, int $year, int $month, array $ctx): array
    {
        $cfgRow = DB::table('employee_payroll_configs')->where('employee_id', $emp->id)->first();
        $gross = $cfgRow ? Money::round2($cfgRow->gross_monthly) : null;
        $hasSalary = $gross !== null && $gross->isGreaterThan(0);
        $cfg = $cfgRow ? PayrollCalculator::normalizePayrollConfig(json_decode((string) $cfgRow->config_json, true)) : null;
        $daily = $hasSalary ? Money::round2(Money::div($gross, $ctx['days'])) : null;

        $records = DB::table('attendance_records')->where('employee_id', $emp->id)
            ->whereBetween('date', [$ctx['from'], $ctx['to']])->orderBy('date')->get()
            ->keyBy(fn ($r) => substr((string) $r->date, 0, 10));
        $leaveByDate = $this->approvedLeaveDays($emp->id, $ctx['from'], $ctx['to']);
        $ulobHistory = $this->ulobDatesBefore($emp->id, $ctx);

        $joinKey = $emp->joined_at ? Tz::ist($emp->joined_at)->format('Y-m-d') : null;
        $exitKey = $emp->exit_at ? Tz::ist($emp->exit_at)->format('Y-m-d') : null;

        $counts = [
            'present' => 0, 'late' => 0, 'absent' => 0, 'halfDays' => 0, 'lateHalfDays' => 0, 'paidLeave' => 0,
            'ulob' => 0, 'ulobPenaltyDays' => 0, 'paidHolidays' => 0, 'unpaidHolidays' => 0,
            'paidWeeklyOffs' => 0, 'unpaidWeeklyOffs' => 0, 'missingCheckouts' => 0, 'workMinutes' => 0,
            'overtimeMinutes' => 0, 'countedDays' => 0, 'notCountedDays' => 0,
        ];
        $paidDays = Money::money(0);
        $lateNo = 0;
        $ulobInWindow = $ulobHistory;
        $ulobWarning = false;
        $days = [];

        for ($d = 1; $d <= $ctx['days']; $d++) {
            $key = sprintf('%04d-%02d-%02d', $year, $month, $d);
            $dow = (int) CarbonImmutable::create($year, $month, $d, 0, 0, 0, 'UTC')->dayOfWeek;
            $rec = $records[$key] ?? null;
            $cal = AttendanceCalendar::resolveCalendarDay([
                'dateKey' => $key, 'utcDay' => $dow, 'holiday' => $ctx['holidayByDate'][$key] ?? null,
                'lastSaturday' => $ctx['lastSaturday'], 'hasCheckIn' => (bool) $rec?->check_in_at,
            ]);

            $day = [
                'date' => $key, 'dayName' => self::DAY_NAMES[$dow], 'recordId' => $rec?->id,
                'status' => null, 'statusLabel' => null, 'source' => null, 'counted' => true,
                'holidayName' => $cal['holidayName'], 'holidayType' => $cal['holidayType'] ?? null, 'expectedStatus' => null, 'paid' => null, 'fraction' => 0.0, 'earning' => null,
                'isLate' => (bool) ($rec?->is_late ?? false), 'lateMinutes' => (int) ($rec?->late_minutes ?? 0),
                'lateNo' => null, 'lateConverted' => false, 'override' => (bool) ($rec?->status_override ?? false),
                'checkInAt' => $rec?->check_in_at ? Tz::iso(CarbonImmutable::parse($rec->check_in_at, 'UTC')) : null,
                'checkOutAt' => $rec?->check_out_at ? Tz::iso(CarbonImmutable::parse($rec->check_out_at, 'UTC')) : null,
                'workMinutes' => null, 'overtimeMinutes' => 0, 'open' => false,
                'missingCheckout' => $rec?->check_out_source === 'SYSTEM_LOGOUT',
                'ulobNo' => null, 'ulobPenaltyDays' => 0,
            ];

            // Outside employment, or not happened yet → not counted, unpaid.
            $beforeJoin = $joinKey !== null && $key < $joinKey;
            $afterExit = $exitKey !== null && $key > $exitKey;
            $future = $key > $ctx['today'] || ($key === $ctx['today'] && ! $rec);
            if ($beforeJoin || $afterExit || $future) {
                $day['counted'] = false;
                $day['source'] = $beforeJoin ? 'before_joining' : ($afterExit ? 'after_exit' : 'future');
                if (! $beforeJoin && ! $afterExit) {
                    // What the day will be without a punch (calendar day off / approved leave); null = a working day.
                    $expected = $this->resolveStatus(null, $cal, $leaveByDate[$key] ?? null)[0];
                    $day['expectedStatus'] = $expected === 'A' ? null : $expected;
                }
                $counts['notCountedDays']++;
                $days[] = $day;

                continue;
            }

            [$status, $source, $paid] = $this->resolveStatus($rec, $cal, $leaveByDate[$key] ?? null);
            $day['source'] = $source;

            if ($rec && $rec->check_in_at && ! $rec->check_out_at) {
                $day['open'] = true;
            }
            if ($rec && $rec->check_in_at && $rec->check_out_at) {
                $day['workMinutes'] = $rec->work_minutes !== null ? (int) $rec->work_minutes
                    : (int) round((strtotime((string) $rec->check_out_at) - strtotime((string) $rec->check_in_at)) / 60);
                $day['overtimeMinutes'] = $day['missingCheckout'] ? 0 : (int) ($rec->overtime_minutes ?? 0);
            }

            // Late-mark cycle: every Nth late mark in the month becomes a half day (never on SA-set days).
            if ($rec && $rec->is_late && in_array($status, ['P', 'L', 'HD'], true)) {
                $lateNo++;
                $day['lateNo'] = $lateNo;
                if ($day['override']) {
                    // SA-set day keeps its status; it still counts as the late-mark half day when it is one.
                    $day['lateConverted'] = $status === 'HD' && $lateNo % $ctx['lateToHalf'] === 0;
                } else {
                    if ($lateNo % $ctx['lateToHalf'] === 0) {
                        $day['lateConverted'] = true;
                        $status = 'HD';
                    } elseif ($status === 'P') {
                        $status = 'L';
                    }
                }
            } elseif ($rec && ! $rec->is_late && $status === 'L' && ! $day['override']) {
                $status = 'P';
            }

            $fraction = match (true) {
                in_array($status, self::FULL, true) => 1.0,
                $status === 'HD' => 0.5,
                in_array($status, ['WO', 'PH', 'H'], true) => $paid ? 1.0 : 0.0,
                default => 0.0, // A, ULOB
            };

            // ULOB: rolling window count, warning at N, penalty day from the Mth occurrence.
            if ($status === 'ULOB') {
                $windowStart = CarbonImmutable::parse($key, 'UTC')->subMonthsNoOverflow($ctx['ulobWindowMonths'])->format('Y-m-d');
                $ulobInWindow = array_values(array_filter($ulobInWindow, fn ($k) => $k > $windowStart));
                $ulobInWindow[] = $key;
                $n = count($ulobInWindow);
                $day['ulobNo'] = $n;
                if ($n >= $ctx['ulobWarnAt']) {
                    $ulobWarning = true;
                }
                if ($n >= $ctx['ulobPenaltyFrom']) {
                    $day['ulobPenaltyDays'] = $ctx['ulobPenaltyDays'];
                    $counts['ulobPenaltyDays'] += $ctx['ulobPenaltyDays'];
                }
            }

            $day['status'] = $status;
            $day['statusLabel'] = self::STATUS_LABELS[$status] ?? $status;
            $day['paid'] = in_array($status, ['WO', 'PH', 'H'], true) ? $paid : null;
            $day['fraction'] = $fraction;
            if ($daily !== null) {
                $earn = Money::round2(Money::mul($daily, $fraction));
                if ($day['ulobPenaltyDays'] > 0) {
                    $earn = Money::sub($earn, Money::mul($daily, $day['ulobPenaltyDays']));
                }
                $day['earning'] = Money::toNumber($earn);
            }

            $paidDays = Money::add($paidDays, $fraction);
            $counts['countedDays']++;
            if ($day['isLate'] && $day['lateNo'] !== null) {
                $counts['late']++;
            }
            if ($day['missingCheckout']) {
                $counts['missingCheckouts']++;
            }
            $counts['workMinutes'] += (int) ($day['workMinutes'] ?? 0);
            $counts['overtimeMinutes'] += (int) $day['overtimeMinutes'];
            match ($status) {
                'P', 'L', 'WFH', 'OD' => $counts['present']++,
                'HD' => $counts['halfDays']++,
                'A' => $counts['absent']++,
                'PL' => $counts['paidLeave']++,
                'ULOB' => $counts['ulob']++,
                'WO' => $paid ? $counts['paidWeeklyOffs']++ : $counts['unpaidWeeklyOffs']++,
                'PH', 'H' => $paid ? $counts['paidHolidays']++ : $counts['unpaidHolidays']++,
                default => null,
            };
            if ($day['lateConverted']) {
                $counts['lateHalfDays']++;
            }
            $days[] = $day;
        }

        $paidDays = Money::nonNegative(Money::sub($paidDays, $counts['ulobPenaltyDays']));
        $unpaidDays = Money::nonNegative(Money::sub($counts['countedDays'] + $counts['notCountedDays'], $paidDays));

        $pay = $this->pay($emp, $cfg, $gross, $hasSalary, $paidDays, $counts, $ctx);

        return [
            'employee' => [
                'id' => $emp->id, 'code' => $emp->employee_code,
                'name' => trim($emp->first_name.' '.($emp->last_name ?? '')),
                'department' => $emp->department, 'designation' => $emp->designation,
                'joinedAt' => $joinKey,
            ],
            'year' => $year, 'month' => $month, 'calendarDays' => $ctx['days'],
            'grossMonthly' => $hasSalary ? Money::toNumber($gross) : null,
            'dailySalary' => $daily !== null ? Money::toNumber($daily) : null,
            'paidDays' => Money::toNumber($paidDays),
            'unpaidDays' => Money::toNumber($unpaidDays),
            'counts' => $counts,
            'ulob' => ['inWindow' => count($ulobInWindow), 'warning' => $ulobWarning, 'windowMonths' => $ctx['ulobWindowMonths']],
            'days' => $days,
        ] + $pay;
    }

    /** @return array{0:string,1:string,2:bool} [status, source, paid] for a counted day */
    private function resolveStatus(?object $rec, array $cal, ?array $leave): array
    {
        $calPaid = (bool) $cal['paid'];
        if ($rec) {
            $st = (string) $rec->status;
            if (! $rec->check_in_at && in_array($st, ['WO', 'PH', 'H'], true)) {
                // Calendar day off kept on the row; a day off HR set on a working day is paid.
                return [$st, 'record', $cal['autoStatus'] ? $calPaid : true];
            }
            if (! $rec->check_in_at && $st === 'A' && $cal['autoStatus'] && ! $rec->status_override) {
                // An auto-created "A" row on a weekly off / holiday never beats the calendar.
                return [$cal['autoStatus'], 'calendar', $calPaid];
            }

            return [$st, 'record', true];
        }
        if ($cal['autoStatus']) {
            return [$cal['autoStatus'], 'calendar', $calPaid];
        }
        if ($leave) {
            return [$leave['paid'] ? ($leave['half'] ? 'HD' : 'PL') : 'ULOB', 'leave', true];
        }

        return ['A', 'no_entry', true];
    }

    /** Approved leave by date: [dateKey => ['paid'=>bool,'half'=>bool]]. */
    private function approvedLeaveDays(string $employeeId, string $from, string $to): array
    {
        $apps = DB::table('leave_applications as a')->join('leave_types as t', 't.id', '=', 'a.leave_type_id')
            ->where('a.employee_id', $employeeId)->where('a.status', 'APPROVED')
            ->where('a.from_date', '<=', $to)->where('a.to_date', '>=', $from)
            ->get(['a.from_date', 'a.to_date', 'a.is_half_day', 't.is_paid', 't.code']);
        $out = [];
        foreach ($apps as $a) {
            $d = CarbonImmutable::parse(substr((string) $a->from_date, 0, 10), 'UTC');
            $end = CarbonImmutable::parse(substr((string) $a->to_date, 0, 10), 'UTC');
            $paid = (bool) $a->is_paid && strtoupper((string) $a->code) !== 'ULOB' && strtoupper((string) $a->code) !== 'LWP';
            for (; $d->lessThanOrEqualTo($end); $d = $d->addDay()) {
                $out[$d->format('Y-m-d')] = ['paid' => $paid, 'half' => (bool) $a->is_half_day];
            }
        }

        return $out;
    }

    /** ULOB dates inside the rolling window that ends just before this month. */
    private function ulobDatesBefore(string $employeeId, array $ctx): array
    {
        $start = CarbonImmutable::parse($ctx['from'], 'UTC')->subMonthsNoOverflow($ctx['ulobWindowMonths'])->format('Y-m-d');
        $end = CarbonImmutable::parse($ctx['from'], 'UTC')->subDay()->format('Y-m-d');
        $rows = DB::table('attendance_records')->where('employee_id', $employeeId)->where('status', 'ULOB')
            ->whereBetween('date', [$start, $end])->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all();
        $recorded = DB::table('attendance_records')->where('employee_id', $employeeId)
            ->whereBetween('date', [$start, $end])->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->flip()->all();
        foreach ($this->approvedLeaveDays($employeeId, $start, $end) as $k => $l) {
            if (! $l['paid'] && ! isset($recorded[$k]) && $k >= $start && $k <= $end) {
                $rows[] = $k;
            }
        }
        sort($rows);

        return array_values(array_unique($rows));
    }

    // ── money ────────────────────────────────────────────────────────────────────────────

    private function pay(Employee $emp, ?array $cfg, $gross, bool $hasSalary, $paidDays, array $counts, array $ctx): array
    {
        $none = [
            'earnings' => null, 'incentive' => ['eligible' => false, 'amount' => null, 'reasons' => ['No salary configured']],
            'deductions' => null, 'totalEarnings' => null, 'totalDeductions' => null, 'netPayable' => null,
        ];
        if (! $hasSalary || ! $cfg) {
            return $none;
        }

        $base = Money::round2(Money::div(Money::mul($gross, $paidDays), $ctx['days']));

        // After approval the run settles reimbursements, loan EMIs, damage charges and the security
        // deposit (they stop being "pending"), so for an approved/locked month take those amounts
        // from the approved payslip. Attendance-based pay is frozen by the payroll lock anyway.
        $settled = $this->settledItems($emp->id, $ctx);
        $settledAmt = fn (string $code) => $settled === null ? null
            : Money::sumBy(array_filter($settled, fn ($i) => ($i['code'] ?? null) === $code), fn ($i) => $i['amount'] ?? 0);

        // Incentive
        $r = $ctx['incentive'];
        $reasons = [];
        if (! $r['enabled'] || $r['amount'] <= 0) {
            $reasons[] = 'Incentive disabled';
        }
        if ($counts['late'] > $r['maxLateMarks']) {
            $reasons[] = "{$counts['late']} late marks (max {$r['maxLateMarks']})";
        }
        if ($r['requireNoHalfDay'] && $counts['halfDays'] > 0) {
            $reasons[] = 'Half day in month';
        }
        if ($r['requireNoAbsent'] && $counts['absent'] > 0) {
            $reasons[] = 'Absent in month';
        }
        if ($r['requireNoUlob'] && $counts['ulob'] > 0) {
            $reasons[] = 'ULOB in month';
        }
        $eligible = $reasons === [];
        $incentive = $eligible ? Money::round2($r['amount']) : Money::money(0);

        // Fixed allowances on top of gross (unchanged rule) and approved reimbursements.
        $extra = [];
        $names = ['basic' => 'Basic', 'hra' => 'HRA', 'medical' => 'Medical Allowance', 'travel' => 'Travel Allowance',
            'internet' => 'Internet Allowance', 'overtime' => 'Overtime', 'bonus' => 'Bonus', 'incentive' => 'Incentive (fixed)',
            'special' => 'Special Allowance'];
        foreach ($names as $k => $label) {
            $amt = $cfg['allowances'][$k] ?? null;
            if (Js::isNumber($amt) && $amt > 0) {
                $extra[] = ['code' => strtoupper($k === 'overtime' ? 'OT' : $k), 'name' => $label, 'amount' => Money::toNumber(Money::round2($amt))];
            }
        }
        foreach ($cfg['allowances']['custom'] ?? [] as $c) {
            $amt = is_array($c) ? ($c['amount'] ?? null) : null;
            if (Money::money(Js::m($amt))->isGreaterThan(0)) {
                $extra[] = ['code' => 'CUSTOM_EARN', 'name' => $c['name'] ?? 'Allowance', 'amount' => Money::toNumber(Money::round2(Js::m($amt)))];
            }
        }
        $reimb = $settledAmt('REIMB') ?? Money::sum(DB::table('reimbursement_claims')->where('employee_id', $emp->id)->where('status', 'APPROVED')
            ->whereNull('paid_in_payroll_id')->pluck('amount')->all());
        if ($reimb->isGreaterThan(0)) {
            $extra[] = ['code' => 'REIMB', 'name' => 'Reimbursement', 'amount' => Money::toNumber($reimb)];
        }
        $extraTaxable = Money::sumBy(array_filter($extra, fn ($e) => $e['code'] !== 'REIMB'), fn ($e) => $e['amount']);
        $totalEarnings = Money::add($base, $incentive, Money::sumBy($extra, fn ($e) => $e['amount']));

        // Deductions
        $d = $cfg['deductions'];
        $pf = Money::money(0);
        if (Js::truthy($d['pf']['enabled'] ?? false)) {
            $fixed = ($d['pf']['mode'] ?? null) === 'fixed' ? Js::number($d['pf']['value'] ?? 0) : 0;
            $pf = Money::round2($fixed > 0 ? $fixed : $ctx['pfFixed']);
        }
        $tds = Money::money(0);
        if (($d['tds']['enabled'] ?? true) !== false) {
            if (($d['tds']['mode'] ?? null) === 'fixed') {
                $tds = Money::round2(Js::m($d['tds']['value'] ?? 0));
            } else {
                $tdsBase = $ctx['tdsBase'] === 'gross' ? $gross : Money::add($base, $incentive, $extraTaxable);
                $tds = Money::round2(Money::percentOf($tdsBase, $ctx['tdsPercent']));
            }
        }
        $esd = $settledAmt('ESD') ?? Money::money(PayrollCalculator::calcEsdForMonth($d['esd'])['amount']);
        [$esi, $pt] = $this->esiPt($emp, $cfg, $gross, Money::add($base, $incentive, $extraTaxable), $ctx);

        $other = [];
        foreach ($d['custom'] ?? [] as $c) {
            $amt = is_array($c) ? ($c['amount'] ?? null) : null;
            if (Money::money(Js::m($amt))->isGreaterThan(0)) {
                $other[] = ['code' => 'CUSTOM', 'name' => $c['name'] ?? 'Deduction', 'amount' => Money::toNumber(Money::round2(Js::m($amt)))];
            }
        }
        $emi = $settledAmt('LOAN_EMI') ?? Money::sum(DB::table('loan_emi_schedules as s')->join('loan_advances as la', 'la.id', '=', 's.loan_advance_id')
            ->where('la.employee_id', $emp->id)->where('la.status', 'ACTIVE')
            ->where('s.due_year', $ctx['year'])->where('s.due_month', $ctx['month'])->whereNull('s.paid_at')->pluck('s.amount')->all());
        if ($emi->isGreaterThan(0)) {
            $other[] = ['code' => 'LOAN_EMI', 'name' => 'Loan/Advance EMI', 'amount' => Money::toNumber($emi)];
        }
        $damage = $settledAmt('ASSET_DAMAGE') ?? Money::sum(DB::table('asset_damage_charges')->where('employee_id', $emp->id)->where('status', 'PENDING')->pluck('amount')->all());
        if ($damage->isGreaterThan(0)) {
            $other[] = ['code' => 'ASSET_DAMAGE', 'name' => 'Asset Damage', 'amount' => Money::toNumber($damage)];
        }
        $otherTotal = Money::sumBy($other, fn ($o) => $o['amount']);
        $totalDed = Money::add($pf, $tds, $esd, $esi, $pt, $otherTotal);
        $net = Money::sub($totalEarnings, $totalDed);

        $n = fn ($v) => Money::toNumber($v);

        return [
            'earnings' => [
                'base' => $n($base),
                'incentive' => $n($incentive),
                'extra' => $extra,
                'absentDeduction' => $n(Money::round2(Money::div(Money::mul($gross, $counts['absent']), $ctx['days']))),
                'halfDayDeduction' => $n(Money::round2(Money::div(Money::mul($gross, ($counts['halfDays'] - $counts['lateHalfDays']) * 0.5), $ctx['days']))),
                'lateHalfDayDeduction' => $n(Money::round2(Money::div(Money::mul($gross, $counts['lateHalfDays'] * 0.5), $ctx['days']))),
                'ulobDeduction' => $n(Money::round2(Money::div(Money::mul($gross, $counts['ulob'] + $counts['ulobPenaltyDays']), $ctx['days']))),
            ],
            'incentive' => ['eligible' => $eligible, 'amount' => $n(Money::round2($r['amount'])), 'reasons' => $reasons],
            'deductions' => [
                'pf' => $n($pf), 'tds' => $n($tds), 'esd' => $n($esd), 'esi' => $n($esi), 'pt' => $n($pt),
                'other' => $other, 'otherTotal' => $n($otherTotal),
                'tdsBasis' => $ctx['tdsBase'] === 'gross' ? "{$ctx['tdsPercent']}% of monthly gross" : "{$ctx['tdsPercent']}% of earnings",
            ],
            'totalEarnings' => $n($totalEarnings),
            'totalDeductions' => $n($totalDed),
            'netPayable' => $n($net),
        ];
    }

    /** Earning + deduction items of this employee's line in an APPROVED/LOCKED run for the month, else null. */
    private function settledItems(string $employeeId, array $ctx): ?array
    {
        $line = DB::table('payroll_lines as l')->join('payroll_runs as r', 'r.id', '=', 'l.payroll_run_id')
            ->where('r.company_id', $ctx['companyId'])->where('r.year', $ctx['year'])->where('r.month', $ctx['month'])
            ->whereIn('r.status', ['APPROVED', 'LOCKED'])->where('l.employee_id', $employeeId)
            ->first(['l.earnings_json', 'l.deductions_json']);
        if (! $line) {
            return null;
        }
        $items = fn ($j) => is_array($v = is_string($j) ? json_decode($j, true) : $j) ? $v : [];

        return array_merge($items($line->earnings_json), $items($line->deductions_json));
    }

    /** ESI / PT stay on the statutory engine (0 for current staff). @return array{0:\Brick\Math\BigDecimal,1:\Brick\Math\BigDecimal} */
    private function esiPt(Employee $emp, array $cfg, $gross, $monthlyGross, array $ctx): array
    {
        $zero = Money::money(0);
        $esiOn = Js::truthy($cfg['deductions']['esi']['enabled'] ?? false);
        $ptOn = ($cfg['deductions']['professionalTax']['enabled'] ?? false) && ($emp->pt_state || ($cfg['deductions']['professionalTax']['mode'] ?? '') === 'fixed');
        if ((! $esiOn && ! $ptOn) || $ctx['statutoryRules'] === null) {
            return [$zero, $zero];
        }
        $p = PayrollCalculator::calcPayrollPreview($gross, $cfg, [
            'rules' => $ctx['statutoryRules'], 'year' => $ctx['year'], 'month' => $ctx['month'],
            'taxRegime' => $emp->tax_regime, 'declaredDeductions' => $emp->old_regime_declared_deductions ?? 0,
            'ptState' => $emp->pt_state, 'gender' => $emp->gender, 'monthlyGross' => $monthlyGross,
        ]);

        return [Money::money($esiOn ? $p['esi'] : 0), Money::money($ptOn ? $p['professionalTax'] : 0)];
    }
}
