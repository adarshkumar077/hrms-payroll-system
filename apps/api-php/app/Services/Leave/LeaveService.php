<?php

namespace App\Services\Leave;

use App\Exceptions\ApiException;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveApprovalStep;
use App\Models\LeaveBalance;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveType;
use App\Services\Attendance\AttendanceFormat;
use App\Services\Attendance\Tz;
use App\Support\AuthUser;
use App\Support\Audit;
use App\Support\Cuid;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Port of apps/api/src/leave/leave.service.ts. */
class LeaveService
{
    private const EMP_BRIEF = ['id', 'employee_code', 'first_name', 'last_name', 'department'];

    /** Earned / paid-leave bucket: PL, plus legacy EL / EARNED codes (rules §5). */
    public const EARNED_CODES = ['PL', 'EL', 'EARNED'];

    public function __construct(
        private readonly LeaveWorkflow $workflow = new LeaveWorkflow,
        private readonly LeaveAttendanceSync $attendanceSync = new LeaveAttendanceSync,
    ) {}

    public static function isEarnedCode(?string $code): bool
    {
        return in_array(strtoupper((string) $code), self::EARNED_CODES, true);
    }

    /** Completed months of service on the company clock (a month counts once its day is reached). */
    public static function completedMonths(DateTimeInterface $joinedAt, DateTimeInterface $asOf): int
    {
        $j = Tz::ist($joinedAt);
        $n = Tz::ist($asOf);
        $months = ($n->year - $j->year) * 12 + ($n->month - $j->month);
        if ($n->day < $j->day) {
            $months--;
        }

        return max(0, $months);
    }

    private function probationMonths(string $companyId): int
    {
        return (int) $this->setting($companyId, 'leave.probation_months', 6);
    }

    /** The company's PL type (legacy EL renamed to PL by ensureDefaultTypes). */
    private function earnedType(string $companyId): LeaveType
    {
        $t = LeaveType::where('company_id', $companyId)->whereIn('code', self::EARNED_CODES)
            ->orderByRaw("CASE code WHEN 'PL' THEN 0 ELSE 1 END")->first();
        if (! $t) {
            $this->ensureDefaultTypes($companyId);
            $t = LeaveType::where('company_id', $companyId)->where('code', 'PL')->firstOrFail();
        }

        return $t;
    }

    private function setting(string $companyId, string $key, mixed $fallback): mixed
    {
        return Settings::get($companyId, $key) ?? $fallback;
    }

    private function isHr(AuthUser $u): bool
    {
        return $u->hasRole('SUPER_ADMIN', 'HR', 'ADMIN');
    }

    /** Node: new Date().getFullYear() on the company (IST) clock. */
    public static function currentYear(?DateTimeInterface $now = null): int
    {
        return Tz::ist($now ?? now('UTC'))->year;
    }

    public static function available(LeaveBalance|array $b): float
    {
        $g = fn ($k) => (float) (is_array($b) ? $b[$k] : $b->{$k});

        return $g('opening') + $g('accrued') + $g('carried_forward') + $g('adjusted') - $g('used') - $g('encashed');
    }

    private static function daysBetween(CarbonImmutable $from, CarbonImmutable $to, bool $half): float|int
    {
        if ($half) {
            return 0.5;
        }

        return intdiv($to->getTimestamp() - $from->getTimestamp(), 86400) + 1;
    }

    /** @return \Illuminate\Support\Collection<int,LeaveType> */
    public function ensureDefaultTypes(string $companyId)
    {
        // Legacy EL becomes PL in place (same id: balances and history are kept).
        if (! LeaveType::where('company_id', $companyId)->where('code', 'PL')->exists()) {
            LeaveType::where('company_id', $companyId)->where('code', 'EL')->update(['code' => 'PL', 'name' => 'Paid Leave']);
        }
        $defs = [
            ['CL', 'Casual Leave', 1, []],
            ['SL', 'Sick Leave', 2, ['requires_attachment' => true]],
            ['PL', 'Paid Leave', 3, []],
            ['CO', 'Comp Off', 4, ['is_paid' => true]],
            ['LWP', 'Leave Without Pay (ULOB)', 5, ['is_paid' => false]],
            ['OTHER', 'Other', 99, ['requires_approval' => true]],
        ];
        foreach ($defs as [$code, $name, $sort, $o]) {
            $existing = LeaveType::where('company_id', $companyId)->where('code', $code)->first();
            if ($existing) {
                $existing->update(['name' => $name]);

                continue;
            }
            LeaveType::create([
                'company_id' => $companyId, 'code' => $code, 'name' => $name, 'sort_order' => $sort,
                'requires_attachment' => $o['requires_attachment'] ?? false,
                'requires_approval' => $o['requires_approval'] ?? true,
                'is_paid' => $o['is_paid'] ?? true,
            ]);
        }

        $chain = DB::table('leave_approval_chains')->where('company_id', $companyId)->where('name', 'default')->exists();
        if (! $chain) {
            $now = now('UTC')->format('Y-m-d H:i:s.v');
            DB::table('leave_approval_chains')->insert([
                'id' => Cuid::generate(), 'company_id' => $companyId, 'name' => 'default',
                'steps_json' => json_encode([['step' => 1, 'role' => 'ADMIN'], ['step' => 2, 'role' => 'HR']]),
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return $this->listTypes($companyId);
    }

    public function listTypes(string $companyId)
    {
        return LeaveType::where('company_id', $companyId)->where('is_active', true)->orderBy('sort_order')->get();
    }

    private function getOrCreateBalance(string $companyId, string $employeeId, string $leaveTypeId, int $year): LeaveBalance
    {
        $b = LeaveBalance::where('employee_id', $employeeId)->where('leave_type_id', $leaveTypeId)->where('year', $year)->first();
        if ($b) {
            return $b;
        }

        return LeaveBalance::create([
            'company_id' => $companyId, 'employee_id' => $employeeId, 'leave_type_id' => $leaveTypeId, 'year' => $year,
            'opening' => 0, 'accrued' => 0, 'used' => 0, 'encashed' => 0, 'carried_forward' => 0, 'adjusted' => 0,
        ])->refresh();
    }

    /** Atomic `column += delta`, like Prisma's { increment }. */
    private function bump(LeaveBalance $b, string $column, float|int $delta): LeaveBalance
    {
        DB::table('leave_balances')->where('id', $b->id)
            ->increment($column, $delta, ['updated_at' => now('UTC')->format('Y-m-d H:i:s.v')]);

        return $b->refresh();
    }

    private function ledger_(string $companyId, string $employeeId, string $typeId, string $entry, float|int $days, float $balanceAfter, ?string $note, ?string $by = null, ?string $applicationId = null): void
    {
        LeaveLedgerEntry::create([
            'company_id' => $companyId, 'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'application_id' => $applicationId, 'entry_type' => $entry, 'days' => $days,
            'balance_after' => $balanceAfter, 'note' => $note, 'created_by' => $by,
        ]);
    }

    private function balanceRow(LeaveBalance $bal, LeaveType $type): array
    {
        return array_merge($bal->toApi(), ['leaveType' => $type->toApi(), 'available' => self::available($bal)]);
    }

    public function balancesForEmployee(string $companyId, string $employeeId, ?int $year = null): array
    {
        if (! Employee::where('id', $employeeId)->where('company_id', $companyId)->exists()) {
            throw new ApiException(404, 'Employee not found');
        }
        $y = $year ?? self::currentYear();
        $types = $this->ensureDefaultTypes($companyId);
        $rows = [];
        foreach ($types as $t) {
            $bal = $this->getOrCreateBalance($companyId, $employeeId, $t->id, $y);
            $rows[] = $this->balanceRow($bal, $t);
        }

        return $rows;
    }

    public function myBalances(AuthUser $user, ?int $year = null): array
    {
        if (! $user->employeeId) {
            throw new ApiException(403, 'No employee profile');
        }

        return $this->balancesForEmployee($user->companyId, $user->employeeId, $year);
    }

    /**
     * PL accrual for the month of $asOf (rules §5): nothing during the first N (6) completed months
     * of service; the first eligible month credits 6 PL, every later month +1. Idempotent: one
     * ACCRUAL per employee per month (leave_ledger.period, unique), so the scheduler and
     * POST /leave/accrual/run can both run safely.
     */
    public function runMonthlyAccrual(string $companyId, ?DateTimeInterface $asOf = null): array
    {
        $asOf = $asOf ? CarbonImmutable::instance($asOf) : CarbonImmutable::now('UTC');
        $probationMonths = $this->probationMonths($companyId);
        $creditAtEnd = $this->setting($companyId, 'leave.credit_at_probation_end', 6);
        $monthlyAfter = $this->setting($companyId, 'leave.monthly_credit_after', 1);

        $earned = $this->earnedType($companyId);
        $employees = Employee::where('company_id', $companyId)->where('is_active', true)->get();
        $local = Tz::ist($asOf);
        $year = $local->year;
        $period = $local->format('Y-m');
        $monthStart = CarbonImmutable::create($local->year, $local->month, 1, 0, 0, 0, Tz::business())->utc();
        $monthEnd = $monthStart->setTimezone(Tz::business())->addMonthNoOverflow()->utc();
        $results = [];

        foreach ($employees as $emp) {
            if (! $emp->joined_at) {
                continue;
            }
            $months = self::completedMonths($emp->joined_at, $asOf);
            if ($months < $probationMonths) {
                $results[] = ['employeeId' => $emp->id, 'credit' => 0, 'period' => $period,
                    'note' => 'Probation month '.($months + 1).'/'.$probationMonths.' — no accrual'];

                continue;
            }

            $accruals = LeaveLedgerEntry::where('employee_id', $emp->id)->where('leave_type_id', $earned->id)->where('entry_type', 'ACCRUAL');
            $already = (clone $accruals)->where(fn ($q) => $q->where('period', $period)
                ->orWhere(fn ($l) => $l->whereNull('period')->where('created_at', '>=', $monthStart)->where('created_at', '<', $monthEnd)))
                ->exists();
            if ($already) {
                $results[] = ['employeeId' => $emp->id, 'credit' => 0, 'period' => $period, 'note' => "Already credited for {$period}", 'skipped' => true];

                continue;
            }
            $first = ! (clone $accruals)->where('days', '>', 0)->exists();
            $credit = $first ? $creditAtEnd : $monthlyAfter;
            $note = $first ? "Probation complete — credited {$creditAtEnd} PL" : "Monthly accrual +{$monthlyAfter} PL";
            if ($credit <= 0) {
                $results[] = ['employeeId' => $emp->id, 'credit' => 0, 'period' => $period, 'note' => $note];

                continue;
            }

            try {
                $updated = DB::transaction(function () use ($companyId, $emp, $earned, $year, $credit, $note, $period) {
                    $bal = $this->getOrCreateBalance($companyId, $emp->id, $earned->id, $year);
                    $next = $this->bump($bal, 'accrued', $credit);
                    LeaveLedgerEntry::create([
                        'company_id' => $companyId, 'employee_id' => $emp->id, 'leave_type_id' => $earned->id,
                        'entry_type' => 'ACCRUAL', 'days' => $credit, 'balance_after' => self::available($next),
                        'note' => "{$note} ({$period})", 'period' => $period,
                    ]);

                    return $next;
                });
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                // a concurrent run credited this month first
                $results[] = ['employeeId' => $emp->id, 'credit' => 0, 'period' => $period, 'note' => "Already credited for {$period}", 'skipped' => true];

                continue;
            }
            $results[] = ['employeeId' => $emp->id, 'credit' => $credit, 'period' => $period, 'note' => $note, 'balance' => self::available($updated)];
        }

        return ['asOf' => $asOf, 'period' => $period, 'results' => $results];
    }

    public function runCarryForward(string $companyId, int $fromYear): array
    {
        $enabled = $this->setting($companyId, 'leave.carry_forward_enabled', true);
        if (! $enabled) {
            return ['message' => 'Carry-forward disabled', 'moved' => 0];
        }
        $maxCf = $this->setting($companyId, 'leave.carry_forward_max', 12);
        $el = LeaveType::where('company_id', $companyId)->whereIn('code', self::EARNED_CODES)
            ->orderByRaw("CASE code WHEN 'PL' THEN 0 ELSE 1 END")->first();
        if (! $el) {
            return ['message' => 'PL type missing', 'moved' => 0];
        }

        $balances = LeaveBalance::where('company_id', $companyId)->where('leave_type_id', $el->id)->where('year', $fromYear)->get();
        $moved = 0;
        foreach ($balances as $b) {
            $carry = min(max(self::available($b), 0), $maxCf);
            if ($carry <= 0) {
                continue;
            }
            DB::transaction(function () use ($companyId, $b, $el, $fromYear, $carry) {
                $next = $this->getOrCreateBalance($companyId, $b->employee_id, $el->id, $fromYear + 1);
                $updated = $this->bump($next, 'carried_forward', $carry);
                $this->ledger_($companyId, $b->employee_id, $el->id, 'CARRY_FORWARD', $carry, self::available($updated), 'Carry forward from '.$fromYear);
            });
            $moved++;
        }

        return ['fromYear' => $fromYear, 'toYear' => $fromYear + 1, 'moved' => $moved, 'maxCf' => $maxCf];
    }

    public function apply(AuthUser $user, array $dto): array
    {
        if (! $user->employeeId) {
            throw new ApiException(403, 'No employee profile');
        }
        $this->ensureDefaultTypes($user->companyId);

        $leaveType = LeaveType::where('id', $dto['leaveTypeId'])->where('company_id', $user->companyId)->where('is_active', true)->first();
        if (! $leaveType) {
            throw new ApiException(404, 'Leave type not found');
        }

        if ($leaveType->requires_attachment && empty($dto['attachmentUrl'])) {
            throw new ApiException(400, 'Attachment required for this leave type');
        }
        if ($leaveType->code === 'OTHER' && empty($dto['otherTypeNote'])) {
            throw new ApiException(400, 'Please describe the leave type (Other)');
        }

        if (self::isEarnedCode($leaveType->code)) {
            $joinedAt = Employee::where('id', $user->employeeId)->value('joined_at');
            $months = $joinedAt ? self::completedMonths(CarbonImmutable::parse($joinedAt, 'UTC'), now('UTC')) : 0;
            $probationMonths = $this->probationMonths($user->companyId);
            if ($months < $probationMonths) {
                throw new ApiException(400, "Paid Leave (PL) is locked until {$probationMonths} months of service (currently {$months}/{$probationMonths}).");
            }
        }

        $from = Tz::dateOnly(Tz::parse($dto['fromDate']));
        $to = Tz::dateOnly(Tz::parse($dto['toDate']));
        if ($to < $from) {
            throw new ApiException(400, 'toDate must be on/after fromDate');
        }

        $isHalf = ! empty($dto['isHalfDay']);
        $days = self::daysBetween($from, $to, $isHalf);
        if ($leaveType->max_days_per_request && $days > $leaveType->max_days_per_request) {
            throw new ApiException(400, "Max {$leaveType->max_days_per_request} days allowed");
        }

        if (self::isEarnedCode($leaveType->code)) {
            $this->assertPlMonthlyCap($user->companyId, $user->employeeId, $from, $to, $isHalf, ['PENDING', 'APPROVED']);
        }
        LeaveAttendanceSync::assertMonthsOpen($user->companyId, $from->format('Y-m-d'), $to->format('Y-m-d'));

        $year = $from->year;
        $bal = $this->getOrCreateBalance($user->companyId, $user->employeeId, $leaveType->id, $year);
        if ($leaveType->code !== 'OTHER' && $leaveType->code !== 'CO' && $leaveType->is_paid && self::available($bal) < $days) {
            throw new ApiException(400, 'Insufficient balance ('.AttendanceFormat::jsNum(self::available($bal)).' available, '.AttendanceFormat::jsNum($days).' requested)');
        }

        $chain = DB::table('leave_approval_chains')->where('company_id', $user->companyId)->where('is_active', true)->first();
        $steps = $chain ? json_decode($chain->steps_json, true) : null;
        $steps = $steps ?: [['step' => 1, 'role' => 'ADMIN'], ['step' => 2, 'role' => 'HR']];

        $emp = Employee::findOrFail($user->employeeId);
        $requiresApproval = (bool) $leaveType->requires_approval;

        $app = DB::transaction(function () use ($user, $leaveType, $from, $to, $days, $isHalf, $dto, $steps, $emp, $requiresApproval) {
            $created = LeaveApplication::create([
                'company_id' => $user->companyId, 'employee_id' => $user->employeeId, 'leave_type_id' => $leaveType->id,
                'from_date' => $from, 'to_date' => $to, 'days' => $days, 'is_half_day' => $isHalf,
                'half_day_session' => $dto['halfDaySession'] ?? null, 'reason' => $dto['reason'] ?? null,
                'other_type_note' => $dto['otherTypeNote'] ?? null, 'attachment_url' => $dto['attachmentUrl'] ?? null,
                'status' => $requiresApproval ? 'PENDING' : 'APPROVED', 'current_step' => 1,
            ]);
            foreach ($steps as $s) {
                LeaveApprovalStep::create([
                    'application_id' => $created->id, 'step_order' => $s['step'], 'approver_role' => $s['role'],
                    'approver_id' => $s['role'] === 'ADMIN' ? $emp->reporting_to_id : null,
                    'status' => (! $requiresApproval && $s['step'] === 1) ? 'APPROVED' : 'PENDING',
                ]);
            }
            $out = $created->refresh()->load(['leaveType', 'steps' => fn ($q) => $q->orderBy('step_order')])->toApi();
            if (! $requiresApproval) {
                $this->debitOnApprove($created->id, $user->id);
            }

            return $out;
        });

        Audit::log($user->companyId, 'CREATE', 'LeaveApplication', $app['id'], $user->id, ['days' => $days, 'leaveType' => $leaveType->code]);

        if ($requiresApproval) {
            try {
                DB::transaction(fn () => $this->workflow->startInstance(
                    $user->companyId, 'LEAVE', 'LeaveApplication', $app['id'], $user->employeeId, $leaveType->code.' '.AttendanceFormat::jsNum($days).' day(s)',
                ));
            } catch (\Throwable) {
                // non-fatal
            }
        }

        try {
            DB::transaction(fn () => $this->notifyHrOfLeave($user, $emp, $leaveType->code, $days, $from, $to));
        } catch (\Throwable) {
            // non-fatal
        }

        return $app;
    }

    private function notifyHrOfLeave(AuthUser $applicant, Employee $emp, string $leaveCode, float|int $days, CarbonImmutable $from, CarbonImmutable $to): void
    {
        $hrEmployeeIds = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('users.company_id', $applicant->companyId)->where('users.status', 'ACTIVE')
            ->whereIn('roles.code', ['HR', 'SUPER_ADMIN'])
            ->whereNotNull('users.employee_id')
            ->select('users.id as uid', 'users.employee_id')->orderBy('users.created_at')->get();

        $name = trim($emp->first_name.' '.($emp->last_name ?? ''));
        $title = "Leave Applied: {$name} ({$emp->employee_code})";
        $body = "{$name} applied for {$leaveCode} leave (".AttendanceFormat::jsNum($days).' day'.($days > 1 ? 's' : '').') from '.$from->format('Y-m-d').' to '.$to->format('Y-m-d').'. Please review.';

        foreach ($hrEmployeeIds as $hr) {
            if (! Employee::where('id', $hr->employee_id)->exists()) {
                continue;
            }
            if ($hr->employee_id === $applicant->employeeId) {
                continue;
            }
            DB::table('notifications')->insert([
                'id' => Cuid::generate(), 'company_id' => $applicant->companyId, 'employee_id' => $hr->employee_id,
                'title' => $title, 'body' => $body, 'category' => 'leave', 'status' => 'SENT',
                'created_at' => now('UTC')->format('Y-m-d H:i:s.v'),
            ]);
        }
    }

    /**
     * At most `leave.pl_max_per_month` (1) PL day per calendar month (rules §5), counting the
     * employee's other PL applications in $statuses plus this request.
     */
    private function assertPlMonthlyCap(string $companyId, string $employeeId, CarbonImmutable $from, CarbonImmutable $to, bool $isHalf, array $statuses, ?string $excludeId = null): void
    {
        $cap = (float) $this->setting($companyId, 'leave.pl_max_per_month', 1);
        $perMonth = [];
        $add = function (CarbonImmutable $f, CarbonImmutable $t, bool $half) use (&$perMonth) {
            for ($d = $f; $d->lessThanOrEqualTo($t); $d = $d->addDay()) {
                $perMonth[$d->format('Y-m')] = ($perMonth[$d->format('Y-m')] ?? 0) + ($half ? 0.5 : 1);
            }
        };
        $add($from, $to, $isHalf);
        $mine = array_keys($perMonth);

        $typeIds = LeaveType::where('company_id', $companyId)->whereIn('code', self::EARNED_CODES)->pluck('id')->all();
        $others = LeaveApplication::where('employee_id', $employeeId)->whereIn('leave_type_id', $typeIds)->whereIn('status', $statuses)
            ->where('from_date', '<=', $to->endOfMonth()->format('Y-m-d'))->where('to_date', '>=', $from->startOfMonth()->format('Y-m-d'))
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))->get();
        foreach ($others as $o) {
            $add(Tz::dateOnly($o->from_date), Tz::dateOnly($o->to_date), (bool) $o->is_half_day);
        }
        foreach ($mine as $ym) {
            if ($perMonth[$ym] > $cap) {
                $label = CarbonImmutable::parse($ym.'-01', 'UTC')->format('F Y');
                throw new ApiException(400, 'Only '.AttendanceFormat::jsNum($cap).' Paid Leave (PL) day can be taken per calendar month ('.$label.' would have '.AttendanceFormat::jsNum($perMonth[$ym]).').');
            }
        }
    }

    /** Final approval: debit the balance (paid types) and write the PL / ULOB attendance rows. */
    private function debitOnApprove(string $applicationId, ?string $actorId): void
    {
        $app = LeaveApplication::findOrFail($applicationId);
        $type = LeaveType::find($app->leave_type_id);
        if (! $type || $type->is_paid) {
            $year = Tz::utc($app->from_date)->year;
            $bal = $this->getOrCreateBalance($app->company_id, $app->employee_id, $app->leave_type_id, $year);
            $updated = $this->bump($bal, 'used', $app->days);
            $this->ledger_($app->company_id, $app->employee_id, $app->leave_type_id, 'DEBIT', $app->days, self::available($updated), 'Leave approved', $actorId, $app->id);
        }
        $this->attendanceSync->write($app, $actorId);
    }

    /** Undo an approved leave: refund the balance and remove the attendance rows it wrote. */
    private function reverseApproved(LeaveApplication $app, ?string $actorId, string $note): void
    {
        $type = LeaveType::find($app->leave_type_id);
        $debited = LeaveLedgerEntry::where('application_id', $app->id)->where('entry_type', 'DEBIT')->exists();
        if ($debited && (! $type || $type->is_paid)) {
            $year = Tz::utc($app->from_date)->year;
            $bal = $this->getOrCreateBalance($app->company_id, $app->employee_id, $app->leave_type_id, $year);
            $updated = $this->bump($bal, 'used', -$app->days);
            $this->ledger_($app->company_id, $app->employee_id, $app->leave_type_id, 'CREDIT', $app->days, self::available($updated), $note, $actorId, $app->id);
        }
        $this->attendanceSync->revert($app, $actorId);
    }

    public function myApplications(AuthUser $user): array
    {
        if (! $user->employeeId) {
            throw new ApiException(403, 'No employee profile');
        }

        return LeaveApplication::where('employee_id', $user->employeeId)
            ->with(['leaveType', 'steps' => fn ($q) => $q->orderBy('step_order')])
            ->orderByDesc('created_at')->get()->map->toApi()->all();
    }

    public function approvalQueue(AuthUser $user): array
    {
        if (! $this->isHr($user) && ! $user->hasRole('ADMIN')) {
            throw new ApiException(403, 'Forbidden');
        }

        $q = LeaveApplication::where('company_id', $user->companyId)->where('status', 'PENDING');

        if ($user->hasRole('ADMIN') && ! $user->hasRole('HR') && ! $user->hasRole('SUPER_ADMIN')) {
            $q->whereHas('steps', function (Builder $s) use ($user) {
                $s->where('status', 'PENDING');
                // Prisma drops `approverId: undefined`, which makes the OR match every pending step.
                if ($user->employeeId) {
                    $s->where(fn ($o) => $o->where('approver_id', $user->employeeId)->orWhere('approver_role', 'ADMIN'));
                }
            });
            if ($user->employeeId) {
                $q->whereHas('employee', fn ($e) => $e->where('reporting_to_id', $user->employeeId));
            }
        }

        return $q->with([
            'leaveType',
            'employee' => fn ($e) => $e->select(self::EMP_BRIEF),
            'steps' => fn ($s) => $s->orderBy('step_order'),
        ])->orderBy('created_at')->get()->map->toApi()->all();
    }

    public function review(AuthUser $user, string $id, array $dto): array
    {
        $isPrivileged = $user->hasRole('SUPER_ADMIN') || $user->hasRole('HR');
        $isManager = $user->hasRole('ADMIN');
        if (! $isPrivileged && ! $isManager) {
            throw new ApiException(403, 'Forbidden');
        }
        if ($dto['status'] !== 'APPROVED' && $dto['status'] !== 'REJECTED') {
            throw new ApiException(400, 'status must be APPROVED or REJECTED');
        }

        $app = LeaveApplication::where('id', $id)->where('company_id', $user->companyId)
            ->with(['steps' => fn ($q) => $q->orderBy('step_order'), 'leaveType', 'employee'])->first();
        if (! $app) {
            throw new ApiException(404, 'Application not found');
        }
        if ($app->status !== 'PENDING') {
            throw new ApiException(400, 'Application is not pending');
        }

        $current = $app->steps->firstWhere('step_order', $app->current_step);
        if (! $current || $current->status !== 'PENDING') {
            throw new ApiException(400, 'No pending step');
        }

        if (! $isPrivileged) {
            $canAct = ($current->approver_id && $current->approver_id === $user->employeeId)
                || ($current->approver_role === 'ADMIN' && $app->employee->reporting_to_id === $user->employeeId);
            if (! $canAct) {
                throw new ApiException(403, 'You are not authorized to review this application');
            }
        }

        if ($dto['status'] === 'APPROVED') {
            LeaveAttendanceSync::assertMonthsOpen($app->company_id, Tz::dateKey($app->from_date), Tz::dateKey($app->to_date));
            if (self::isEarnedCode($app->leaveType?->code)) {
                $this->assertPlMonthlyCap($app->company_id, $app->employee_id, Tz::dateOnly($app->from_date), Tz::dateOnly($app->to_date),
                    (bool) $app->is_half_day, ['APPROVED'], $app->id);
            }
        }

        $result = DB::transaction(function () use ($user, $id, $dto, $app, $current) {
            $current->update([
                'status' => $dto['status'], 'comment' => $dto['comment'] ?? null, 'acted_at' => now('UTC'),
                'approver_id' => $user->employeeId ?? $current->approver_id,
            ]);
            $fresh = LeaveApplication::findOrFail($id);

            if ($dto['status'] === 'REJECTED') {
                $fresh->update(['status' => 'REJECTED']);
            } else {
                $next = $app->steps->firstWhere('step_order', $app->current_step + 1);
                if ($next) {
                    $fresh->update(['current_step' => $next->step_order]);
                } else {
                    $this->debitOnApprove($id, $user->id);
                    $fresh->update(['status' => 'APPROVED']);
                }
            }

            return $fresh->refresh()->load(['leaveType', 'steps', 'employee'])->toApi();
        });

        try {
            DB::transaction(fn () => $this->workflow->syncFromLegacy(
                $user->companyId, 'LeaveApplication', $id, $dto['status'] === 'REJECTED' ? 'REJECT' : 'APPROVE', $user->id, $dto['comment'] ?? null,
            ));
        } catch (\Throwable) {
            // non-fatal
        }

        return $result;
    }

    /**
     * Employee withdraw: a pending application, or an approved one that has not started yet (its
     * balance is refunded and its PL / ULOB attendance rows removed).
     */
    public function cancel(AuthUser $user, string $id): array
    {
        if (! $user->employeeId) {
            throw new ApiException(403, 'Forbidden');
        }
        $app = LeaveApplication::where('id', $id)->where('company_id', $user->companyId)->where('employee_id', $user->employeeId)->first();
        if (! $app) {
            throw new ApiException(404, 'Not Found');
        }
        $today = Tz::ist(now('UTC'))->format('Y-m-d');
        if ($app->status === 'APPROVED' && Tz::dateKey($app->from_date) > $today) {
            LeaveAttendanceSync::assertMonthsOpen($app->company_id, Tz::dateKey($app->from_date), Tz::dateKey($app->to_date));
            DB::transaction(function () use ($app, $user) {
                $this->reverseApproved($app, $user->id, 'Leave withdrawn');
                $app->update(['status' => 'WITHDRAWN']);
            });
            Audit::log($user->companyId, 'UPDATE', 'LeaveApplication', $app->id, $user->id, ['status' => 'WITHDRAWN', 'wasApproved' => true]);

            return $app->refresh()->toApi();
        }
        if ($app->status !== 'PENDING') {
            throw new ApiException(400, 'Only pending or not-yet-started approved applications can be withdrawn');
        }
        $app->update(['status' => 'WITHDRAWN']);

        return $app->refresh()->toApi();
    }

    /** HR / SA cancel of a pending or approved leave (approved: refund + remove its attendance rows). */
    public function hrCancel(AuthUser $user, string $id, ?string $comment = null): array
    {
        if (! $user->hasRole('SUPER_ADMIN') && ! $user->hasRole('HR')) {
            throw new ApiException(403, 'Forbidden');
        }
        $app = LeaveApplication::where('id', $id)->where('company_id', $user->companyId)->first();
        if (! $app) {
            throw new ApiException(404, 'Application not found');
        }
        if (! in_array($app->status, ['PENDING', 'APPROVED'], true)) {
            throw new ApiException(400, 'Only pending or approved applications can be cancelled');
        }
        $wasApproved = $app->status === 'APPROVED';
        if ($wasApproved) {
            LeaveAttendanceSync::assertMonthsOpen($app->company_id, Tz::dateKey($app->from_date), Tz::dateKey($app->to_date));
        }
        DB::transaction(function () use ($app, $user, $wasApproved, $comment) {
            if ($wasApproved) {
                $this->reverseApproved($app, $user->id, $comment ? "Leave cancelled: {$comment}" : 'Leave cancelled by HR');
            }
            $app->update(['status' => 'CANCELLED']);
        });
        Audit::log($user->companyId, 'UPDATE', 'LeaveApplication', $app->id, $user->id, ['status' => 'CANCELLED', 'wasApproved' => $wasApproved]);

        return $app->refresh()->load(['leaveType', 'steps' => fn ($q) => $q->orderBy('step_order')])->toApi();
    }

    public function calendar(string $companyId, string $from, string $to, ?string $employeeId, ?string $status, ?string $department, ?string $search): array
    {
        $q = LeaveApplication::where('company_id', $companyId)
            ->where('from_date', '<=', Tz::dateKey(Tz::parse($to)))
            ->where('to_date', '>=', Tz::dateKey(Tz::parse($from)));

        if ($status && $status !== 'ALL') {
            $q->where('status', $status);
        }
        if ($employeeId) {
            $q->where('employee_id', $employeeId);
        }
        if ($department || $search) {
            $q->whereHas('employee', function (Builder $e) use ($department, $search) {
                if ($department) {
                    $e->where('department', $department);
                }
                if ($search) {
                    $like = '%'.addcslashes($search, '%_\\').'%';
                    $e->where(fn ($o) => $o->where('first_name', 'ilike', $like)
                        ->orWhere('last_name', 'ilike', $like)->orWhere('employee_code', 'ilike', $like));
                }
            });
        }

        return $q->with(['leaveType', 'employee' => fn ($e) => $e->select(self::EMP_BRIEF)])
            ->orderBy('from_date')->get()->map->toApi()->all();
    }

    public function balanceSheet(string $companyId, ?int $year = null): array
    {
        $y = $year ?? self::currentYear();
        $this->ensureDefaultTypes($companyId);
        $employees = Employee::where('company_id', $companyId)->where('is_active', true)
            ->orderBy('employee_code')->get(self::EMP_BRIEF);
        $types = $this->listTypes($companyId);
        $sheet = [];
        foreach ($employees as $emp) {
            $balances = [];
            foreach ($types as $t) {
                $bal = $this->getOrCreateBalance($companyId, $emp->id, $t->id, $y);
                $balances[] = $this->balanceRow($bal, $t);
            }
            $sheet[] = ['employee' => $emp->toApi(), 'balances' => $balances];
        }

        return ['year' => $y, 'sheet' => $sheet];
    }

    public function encashForEmployee(AuthUser $user, string $employeeId, array $dto): array
    {
        if (! $this->isHr($user)) {
            throw new ApiException(403, 'Forbidden');
        }
        $year = self::currentYear();

        return DB::transaction(function () use ($user, $employeeId, $dto, $year) {
            $bal = $this->getOrCreateBalance($user->companyId, $employeeId, $dto['leaveTypeId'], $year);
            if (self::available($bal) < $dto['days']) {
                throw new ApiException(400, 'Insufficient balance');
            }
            $updated = $this->bump($bal, 'encashed', $dto['days']);
            $this->ledger_($user->companyId, $employeeId, $dto['leaveTypeId'], 'ENCASHMENT', $dto['days'], self::available($updated), $dto['note'] ?? 'Leave encashment', $user->id);

            return array_merge($updated->toApi(), ['available' => self::available($updated)]);
        });
    }

    public function adjust(AuthUser $user, array $dto): array
    {
        if (! $this->isHr($user)) {
            throw new ApiException(403, 'Forbidden');
        }
        $year = self::currentYear();

        return DB::transaction(function () use ($user, $dto, $year) {
            $bal = $this->getOrCreateBalance($user->companyId, $dto['employeeId'], $dto['leaveTypeId'], $year);
            $updated = $this->bump($bal, 'adjusted', $dto['days']);
            $this->ledger_($user->companyId, $dto['employeeId'], $dto['leaveTypeId'], 'ADJUSTMENT', $dto['days'], self::available($updated), $dto['note'] ?? 'Manual adjustment', $user->id);

            return array_merge($updated->toApi(), ['available' => self::available($updated)]);
        });
    }

    public function ledger(string $companyId, string $employeeId): array
    {
        return LeaveLedgerEntry::where('company_id', $companyId)->where('employee_id', $employeeId)
            ->with('leaveType')->orderByDesc('created_at')->limit(100)->get()->map->toApi()->all();
    }
}
