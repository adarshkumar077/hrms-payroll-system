<?php

namespace App\Services\Leave;

use App\Models\AttendanceAuditLog;
use App\Models\AttendanceRecord;
use App\Models\LeaveApplication;
use App\Models\LeaveType;
use App\Services\Attendance\AttendanceCalendar;
use App\Services\Attendance\PayrollLock;
use App\Services\Attendance\Tz;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Approved leave → attendance rows (docs/ATTENDANCE-PAYROLL-RULES.md §5): each full leave day
 * becomes PL (paid leave type) or ULOB (unpaid type). Only days without a check-in are written;
 * weekly offs / holidays keep the calendar status; SA/HR-set days (status_override) are never
 * touched. Rows carry leave_application_id so a cancel / withdraw removes exactly what it wrote.
 * Half-day leave writes no row: the MonthLedger resolves it at read time.
 */
final class LeaveAttendanceSync
{
    /** @var array<string,array> "<companyId>:<Y-m>" => calendar context */
    private array $calendars = [];

    public static function statusFor(LeaveType $type): string
    {
        $code = strtoupper((string) $type->code);

        return ($type->is_paid && ! in_array($code, ['ULOB', 'LWP'], true)) ? 'PL' : 'ULOB';
    }

    /** @return string[] date keys from..to inclusive */
    public static function dateKeys(LeaveApplication $app): array
    {
        $d = CarbonImmutable::parse(Tz::dateKey($app->from_date), 'UTC');
        $end = CarbonImmutable::parse(Tz::dateKey($app->to_date), 'UTC');
        $out = [];
        for (; $d->lessThanOrEqualTo($end); $d = $d->addDay()) {
            $out[] = $d->format('Y-m-d');
        }

        return $out;
    }

    /** 409 when any month the leave touches has an APPROVED / LOCKED payroll run. */
    public static function assertMonthsOpen(string $companyId, string $fromKey, string $toKey): void
    {
        $d = CarbonImmutable::parse($fromKey, 'UTC')->startOfMonth();
        $end = CarbonImmutable::parse($toKey, 'UTC');
        for (; $d->lessThanOrEqualTo($end); $d = $d->addMonthNoOverflow()) {
            PayrollLock::assertOpen($companyId, $d->format('Y-m-d'));
        }
    }

    /** Write PL / ULOB rows for an approved leave. @return int rows written */
    public function write(LeaveApplication $app, ?string $actorId): int
    {
        if ($app->is_half_day) {
            return 0;
        }
        $type = LeaveType::find($app->leave_type_id);
        if (! $type) {
            return 0;
        }
        $status = self::statusFor($type);
        $n = 0;
        foreach (self::dateKeys($app) as $key) {
            if ($this->isCalendarDayOff($app->company_id, $key)) {
                continue;
            }
            $rec = AttendanceRecord::where('employee_id', $app->employee_id)->where('date', $key)->first();
            if ($rec && ($rec->check_in_at || $rec->status_override || ! in_array($rec->status, ['A', 'PL', 'ULOB'], true))) {
                continue; // worked, set by SA/HR, or another explicit status: leave it alone
            }
            $note = (string) json_encode(['note' => 'Leave approved', 'leaveApplicationId' => $app->id], JSON_UNESCAPED_SLASHES);
            if ($rec) {
                $rec->update(['status' => $status, 'leave_application_id' => $app->id]);
            } else {
                $rec = AttendanceRecord::create([
                    'company_id' => $app->company_id, 'employee_id' => $app->employee_id, 'date' => $key,
                    'status' => $status, 'method' => 'MANUAL', 'source_note' => $note, 'leave_application_id' => $app->id,
                ]);
            }
            $this->audit($app, $rec->id, $actorId, 'LEAVE_APPLIED', null, ['status' => $status, 'date' => $key], "{$type->code} leave approved");
            $n++;
        }

        return $n;
    }

    /** Remove the rows this leave wrote that nobody touched since. @return int rows removed */
    public function revert(LeaveApplication $app, ?string $actorId): int
    {
        $rows = AttendanceRecord::where('leave_application_id', $app->id)->whereNull('check_in_at')
            ->where('status_override', false)->whereIn('status', ['PL', 'ULOB'])->get();
        foreach ($rows as $rec) {
            $before = ['status' => $rec->status, 'date' => Tz::dateKey($rec->date)];
            $rec->delete();
            $this->audit($app, null, $actorId, 'LEAVE_REVERTED', $before, null, 'Leave cancelled');
        }
        // Rows that were worked / edited since keep their status but lose the link.
        AttendanceRecord::where('leave_application_id', $app->id)->update(['leave_application_id' => null]);

        return $rows->count();
    }

    private function audit(LeaveApplication $app, ?string $recordId, ?string $actorId, string $action, ?array $before, ?array $after, string $note): void
    {
        AttendanceAuditLog::create([
            'company_id' => $app->company_id, 'record_id' => $recordId, 'employee_id' => $app->employee_id, 'actor_id' => $actorId,
            'action' => $action,
            'before_json' => $before !== null ? json_encode($before + ['leaveApplicationId' => $app->id]) : null,
            'after_json' => $after !== null ? json_encode($after + ['leaveApplicationId' => $app->id]) : null,
            'note' => $note,
        ]);
    }

    private function isCalendarDayOff(string $companyId, string $key): bool
    {
        $y = (int) substr($key, 0, 4);
        $m = (int) substr($key, 5, 2);
        $ck = $companyId.':'.substr($key, 0, 7);
        if (! isset($this->calendars[$ck])) {
            $from = sprintf('%04d-%02d-01', $y, $m);
            $to = sprintf('%04d-%02d-%02d', $y, $m, Tz::daysInMonth($y, $m));
            $rows = DB::table('holidays')->where('company_id', $companyId)
                ->where(fn ($q) => $q->whereBetween('date', [$from, $to])->orWhere('repeat_yearly', true))->get();
            $hol = AttendanceCalendar::holidaysForMonth($rows->map(fn ($h) => [
                'id' => $h->id, 'name' => $h->name, 'date' => substr((string) $h->date, 0, 10), 'type' => $h->type,
                'isPaid' => (bool) $h->is_paid, 'systemTag' => $h->system_tag, 'dayStatus' => $h->day_status,
                'repeatYearly' => (bool) $h->repeat_yearly,
            ])->all(), $y, $m);
            $byDate = [];
            foreach ($hol as $h) {
                $byDate[AttendanceCalendar::toDateKey($h['date'])] = $h;
            }
            $this->calendars[$ck] = ['byDate' => $byDate, 'lastSaturday' => AttendanceCalendar::resolveLastSaturdayOff($y, $m, $hol)];
        }
        $cal = $this->calendars[$ck];
        $day = AttendanceCalendar::resolveCalendarDay([
            'dateKey' => $key, 'utcDay' => (int) CarbonImmutable::parse($key, 'UTC')->dayOfWeek,
            'holiday' => $cal['byDate'][$key] ?? null, 'lastSaturday' => $cal['lastSaturday'], 'hasCheckIn' => false,
        ]);

        return in_array($day['autoStatus'], ['WO', 'PH', 'H'], true);
    }
}
