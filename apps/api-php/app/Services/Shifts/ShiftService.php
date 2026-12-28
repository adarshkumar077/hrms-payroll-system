<?php

namespace App\Services\Shifts;

use App\Exceptions\ApiException;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftChangeRequest;
use App\Services\Holidays\HolidayService;
use App\Support\Audit;
use App\Support\AuthUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Port of apps/api/src/shifts/shifts.service.ts. */
final class ShiftService
{
    private const SHIFT_FIELDS = [
        'name' => 'name', 'startTime' => 'start_time', 'endTime' => 'end_time', 'breakMinutes' => 'break_minutes',
        'graceMinutes' => 'grace_minutes', 'isOvernight' => 'is_overnight',
        'overtimeAfterMinutes' => 'overtime_after_minutes', 'isActive' => 'is_active',
    ];

    private const NULLABLE = ['graceMinutes', 'overtimeAfterMinutes'];

    /** @return Shift[] */
    public function listShifts(string $companyId): array
    {
        return Shift::where('company_id', $companyId)->orderBy('code')->get()->all();
    }

    /** @param array<string,mixed> $dto */
    public function createShift(string $companyId, string $actorId, array $dto): Shift
    {
        $shift = Shift::create([
            'company_id' => $companyId,
            'code' => $dto['code'],
            'name' => $dto['name'],
            'start_time' => $dto['startTime'],
            'end_time' => $dto['endTime'],
            'break_minutes' => $dto['breakMinutes'] ?? 0,
            'grace_minutes' => $dto['graceMinutes'] ?? null,
            'is_overnight' => $dto['isOvernight'] ?? false,
            'overtime_after_minutes' => $dto['overtimeAfterMinutes'] ?? null,
        ])->refresh();
        Audit::log($companyId, 'CREATE', 'Shift', $shift->id, $actorId);

        return $shift;
    }

    /** @param array<string,mixed> $dto */
    public function updateShift(string $companyId, string $actorId, string $id, array $dto): Shift
    {
        $existing = Shift::where('id', $id)->where('company_id', $companyId)->first();
        if (! $existing) {
            throw new ApiException(404, 'Shift not found');
        }
        foreach (self::SHIFT_FIELDS as $k => $col) {
            if (! array_key_exists($k, $dto)) {
                continue;
            }
            if ($dto[$k] === null && ! in_array($k, self::NULLABLE, true)) {
                throw new ApiException(400, 'Invalid request.');
            }
            $existing->{$col} = $dto[$k];
        }
        $existing->save();
        Audit::log($companyId, 'UPDATE', 'Shift', $id, $actorId);

        return $existing->refresh();
    }

    /** @return array<int,array<string,mixed>> */
    public function roster(string $companyId, string $from, string $to): array
    {
        $f = $this->day($from);
        $t = $this->day($to);
        $rows = ShiftAssignment::where('company_id', $companyId)
            ->whereBetween('date', [$f, $t])
            ->with(['shift', 'employee'])
            ->orderBy('date')->orderBy('employee_id')->get();

        return $rows->map(function (ShiftAssignment $a) {
            $out = $a->toApi();
            $e = $a->employee;
            $out['employee'] = $e ? [
                'id' => $e->id, 'employeeCode' => $e->employee_code, 'firstName' => $e->first_name,
                'lastName' => $e->last_name, 'department' => $e->department,
            ] : null;

            return $out;
        })->all();
    }

    /** @param array<string,mixed> $dto */
    public function assign(string $companyId, string $actorId, array $dto): ShiftAssignment
    {
        $shift = Shift::where('id', $dto['shiftId'])->where('company_id', $companyId)->first();
        if (! $shift) {
            throw new ApiException(404, 'Shift not found');
        }
        $emp = Employee::where('id', $dto['employeeId'])->where('company_id', $companyId)->first();
        if (! $emp) {
            throw new ApiException(404, 'Employee not found');
        }
        $date = $this->day($dto['date']);
        $row = ShiftAssignment::where('employee_id', $dto['employeeId'])->where('date', $date)->first();
        if ($row) {
            $row->shift_id = $dto['shiftId'];
            if (array_key_exists('notes', $dto) && $dto['notes'] !== null) {
                $row->notes = $dto['notes'];
            }
            $row->save();
        } else {
            $row = ShiftAssignment::create([
                'company_id' => $companyId, 'employee_id' => $dto['employeeId'], 'shift_id' => $dto['shiftId'],
                'date' => $date, 'notes' => $dto['notes'] ?? null,
            ]);
        }
        $row = $row->refresh()->load(['shift', 'employee']);
        Audit::log($companyId, 'UPDATE', 'ShiftAssignment', $row->id, $actorId);

        return $row;
    }

    /** @param array<string,mixed> $dto @return ShiftAssignment[] */
    public function bulkAssign(string $companyId, string $actorId, array $dto): array
    {
        $results = [];
        foreach ($dto['employeeIds'] ?? [] as $employeeId) {
            $results[] = $this->assign($companyId, $actorId, [
                'employeeId' => $employeeId, 'shiftId' => $dto['shiftId'], 'date' => $dto['date'],
            ]);
        }

        return $results;
    }

    public function myShift(AuthUser $user, ?string $date): ?ShiftAssignment
    {
        if (! $user->employeeId) {
            throw new ApiException(403, 'No employee profile');
        }
        $d = $date ? $this->day($date) : CarbonImmutable::now('UTC')->startOfDay();

        return ShiftAssignment::where('employee_id', $user->employeeId)->where('date', $d)->with('shift')->first();
    }

    /** @param array<string,mixed> $dto */
    public function requestChange(AuthUser $user, array $dto): ShiftChangeRequest
    {
        if (! $user->employeeId) {
            throw new ApiException(403, 'No employee profile');
        }
        $day = $this->day($dto['date']);
        $current = ShiftAssignment::where('employee_id', $user->employeeId)->where('date', $day)->first();
        $toShift = Shift::where('id', $dto['toShiftId'])->where('company_id', $user->companyId)->where('is_active', true)->first();
        if (! $toShift) {
            throw new ApiException(404, 'Target shift not found');
        }

        return ShiftChangeRequest::create([
            'company_id' => $user->companyId, 'employee_id' => $user->employeeId, 'date' => $day,
            'from_shift_id' => $current?->shift_id, 'to_shift_id' => $dto['toShiftId'], 'reason' => $dto['reason'] ?? null,
        ])->refresh()->load(['toShift', 'fromShift']);
    }

    /** @return array<int,array<string,mixed>> */
    public function listChangeRequests(string $companyId, ?string $status): array
    {
        if ($status !== null && ! in_array($status, ['PENDING', 'APPROVED', 'REJECTED', 'CANCELLED'], true)) {
            throw new ApiException(400, 'Invalid request.');
        }
        $q = ShiftChangeRequest::where('company_id', $companyId)->with(['employee', 'fromShift', 'toShift'])->orderByDesc('created_at');
        if ($status) {
            $q->where('status', $status);
        }

        return $q->get()->map(function (ShiftChangeRequest $r) {
            $out = $r->toApi();
            $e = $r->employee;
            $out['employee'] = $e ? [
                'id' => $e->id, 'employeeCode' => $e->employee_code, 'firstName' => $e->first_name, 'lastName' => $e->last_name,
            ] : null;

            return $out;
        })->all();
    }

    /** @param array<string,mixed> $dto */
    public function reviewChange(AuthUser $user, string $id, array $dto): ShiftChangeRequest
    {
        $req = ShiftChangeRequest::where('id', $id)->where('company_id', $user->companyId)->first();
        if (! $req) {
            throw new ApiException(404, 'Request not found');
        }
        if ($req->status !== 'PENDING') {
            throw new ApiException(400, 'Request already reviewed');
        }
        if ($dto['status'] !== 'APPROVED' && $dto['status'] !== 'REJECTED') {
            throw new ApiException(400, 'Invalid status');
        }
        $status = $dto['status'];

        return DB::transaction(function () use ($req, $user, $dto, $status, $id) {
            $req->status = $status;
            $req->reviewed_by = $user->employeeId;
            $req->reviewed_at = now('UTC');
            if (array_key_exists('reviewNote', $dto) && $dto['reviewNote'] !== null) {
                $req->review_note = $dto['reviewNote'];
            }
            $req->save();
            if ($status === 'APPROVED') {
                $date = CarbonImmutable::instance($req->date)->utc()->format('Y-m-d');
                $row = ShiftAssignment::where('employee_id', $req->employee_id)->where('date', $date)->first();
                if ($row) {
                    $row->shift_id = $req->to_shift_id;
                    $row->save();
                } else {
                    ShiftAssignment::create([
                        'company_id' => $req->company_id, 'employee_id' => $req->employee_id,
                        'shift_id' => $req->to_shift_id, 'date' => $date,
                    ]);
                }
            }

            return ShiftChangeRequest::where('id', $id)->with(['toShift', 'employee'])->first();
        });
    }

    /** @return Shift[] */
    public function ensureDefaultShifts(string $companyId): array
    {
        if (Shift::where('company_id', $companyId)->count() > 0) {
            return $this->listShifts($companyId);
        }
        $defaults = [
            ['code' => 'GEN', 'name' => 'General', 'start_time' => '09:30', 'end_time' => '18:30', 'break_minutes' => 60, 'grace_minutes' => 15],
            ['code' => 'MOR', 'name' => 'Morning', 'start_time' => '06:00', 'end_time' => '14:00', 'break_minutes' => 30],
            ['code' => 'EVE', 'name' => 'Evening', 'start_time' => '14:00', 'end_time' => '22:00', 'break_minutes' => 30],
        ];
        foreach ($defaults as $d) {
            Shift::create($d + ['company_id' => $companyId]);
        }

        return $this->listShifts($companyId);
    }

    /** `new Date(str)` as a UTC day (Y-m-d) for a @db.Date column; invalid => Prisma validation error (400). */
    private function day(string $s): string
    {
        $d = HolidayService::parseDate($s);
        if (! $d) {
            throw new ApiException(400, 'Invalid request.');
        }

        return $d->format('Y-m-d');
    }
}
