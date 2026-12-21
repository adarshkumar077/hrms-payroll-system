<?php

namespace App\Services\Attendance;

use App\Exceptions\ApiException;
use App\Models\AttendanceAuditLog;
use App\Models\AttendancePunch;
use App\Models\AttendanceRecord;
use App\Models\BiometricDevice;
use App\Models\Employee;
use App\Models\EmployeeAttendanceCounter;
use App\Models\Holiday;
use App\Models\ShiftAssignment;
use App\Services\Ledger\MonthLedger;
use App\Support\Audit;
use App\Support\AuthUser;
use App\Support\Money;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Port of apps/api/src/attendance/attendance.service.ts. */
class AttendanceService
{
    /** Columns of the list/console/monthly payloads (selfie base64 columns are never selected). */
    private const LIST_COLUMNS = [
        'id', 'employee_id', 'date', 'status', 'check_in_at', 'check_out_at', 'work_minutes', 'overtime_minutes',
        'todays_earnings', 'is_late', 'late_minutes', 'method', 'check_in_latitude', 'check_in_longitude',
        'check_in_address', 'check_in_maps_url', 'check_out_latitude', 'check_out_longitude', 'check_out_address',
        'check_out_maps_url', 'check_out_source',
    ];

    private const EMP_BRIEF = ['id', 'employee_code', 'first_name', 'last_name', 'department'];

    // ── small helpers ───────────────────────────────────────────────────────────

    private function setting(string $companyId, string $key, mixed $fallback): mixed
    {
        return Settings::get($companyId, $key) ?? $fallback;
    }

    private function isHr(AuthUser $u): bool
    {
        return $u->hasRole('SUPER_ADMIN', 'HR', 'ADMIN');
    }

    private function isAttendanceManager(AuthUser $u): bool
    {
        return $u->hasRole('SUPER_ADMIN', 'HR');
    }

    private function assertEmployeeScope(AuthUser $u, string $employeeId): void
    {
        if ($this->isHr($u)) {
            return;
        }
        if (! $u->employeeId || $u->employeeId !== $employeeId) {
            throw new ApiException(403, 'You can only access your own employee data');
        }
    }

    private static function jsRound(int|float $v): int
    {
        return (int) AttendanceFormat::jsRound($v);
    }

    private function recordSnapshot(AttendanceRecord $record): string
    {
        return (string) json_encode(Money::serializeMoney($record->toApi()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function withSignedSelfies(?array $record): ?array
    {
        return SelfieStorage::mapUrls($record, fn (string $key) => ObjectStorage::signedUrl($key, SelfieStorage::URL_TTL_SECONDS));
    }

    private static function haversineM(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371000;
        $rad = fn ($v) => ($v * M_PI) / 180;
        $dLat = $rad($lat2 - $lat1);
        $dLon = $rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos($rad($lat1)) * cos($rad($lat2)) * sin($dLon / 2) ** 2;

        return 2 * $r * asin(sqrt($a));
    }

    private static function scheduledMinutesBetween(string $startHm, string $endHm): int
    {
        [$sh, $sm] = array_map(fn ($x) => (int) $x, array_pad(explode(':', $startHm), 2, 0));
        [$eh, $em] = array_map(fn ($x) => (int) $x, array_pad(explode(':', $endHm), 2, 0));
        $mins = $eh * 60 + $em - ($sh * 60 + $sm);
        if ($mins <= 0) {
            $mins += 24 * 60;
        }

        return $mins > 0 ? $mins : 480;
    }

    /** Node's parseHm: HH:mm on the (company-local) calendar day of $on. */
    private static function parseHm(string $hm, CarbonImmutable $on): CarbonImmutable
    {
        $p = array_pad(explode(':', $hm), 2, 0);

        return Tz::ist($on)->setTime((int) $p[0], (int) $p[1], 0)->utc();
    }

    private function writeAttendanceAudit(string $companyId, string $recordId, string $employeeId, ?string $actorId, string $action, ?string $before = null, ?string $after = null, ?string $note = null): void
    {
        AttendanceAuditLog::create([
            'company_id' => $companyId, 'record_id' => $recordId, 'employee_id' => $employeeId, 'actor_id' => $actorId,
            'action' => $action, 'before_json' => $before, 'after_json' => $after, 'note' => $note,
        ]);
    }

    private function grossMonthly(string $employeeId): mixed
    {
        return DB::table('employee_payroll_configs')->where('employee_id', $employeeId)->value('gross_monthly');
    }

    private function shiftFor(string $employeeId, CarbonImmutable $day): ?\App\Models\Shift
    {
        $a = ShiftAssignment::where('employee_id', $employeeId)->where('date', Tz::dateKey($day))->first();

        return $a ? \App\Models\Shift::find($a->shift_id) : null;
    }

    private function ingestSelfie(string $companyId, string $recordId, string $punchType, CarbonImmutable $at, ?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (SelfieStorage::isStorageRef($value)) {
            throw new ApiException(400, 'Invalid selfie value');
        }
        if (! SelfieStorage::isDataImageUrl($value)) {
            return $value;
        }
        ['buffer' => $buffer, 'mime' => $mime] = SelfieStorage::decodeDataUrl($value);
        $key = SelfieStorage::buildKey($companyId, $recordId, $punchType, $at, $mime);
        ObjectStorage::put($key, $buffer);

        return SelfieStorage::KEY_PREFIX.$key;
    }

    /** @return array{workMinutes:int, overtimeMinutes:int, todaysEarnings:float} */
    private function computeOvertimeAndEarnings(string $companyId, string $employeeId, CarbonImmutable $day, CarbonImmutable $punchedAt, CarbonImmutable $checkInAt, string $status, ?\App\Models\Shift $shift): array
    {
        $workMinutes = self::jsRound(($punchedAt->getTimestamp() - $checkInAt->getTimestamp()) / 60);

        $workStart = $this->setting($companyId, 'office.work_start', '10:15');
        $workEnd = $this->setting($companyId, 'office.work_end', '18:30');
        $startHm = $shift?->start_time ?? $workStart;
        $endHm = $shift?->end_time ?? $workEnd;
        $scheduled = self::scheduledMinutesBetween((string) $startHm, (string) $endHm) ?: 480;
        $overtimeAfter = $shift?->overtime_after_minutes ?? 0;
        $overtimeMinutes = max(0, $workMinutes - ($scheduled + $overtimeAfter));

        $gross = $this->grossMonthly($employeeId);
        $dailySalary = DailyPay::dailySalary($gross ?? 0, Tz::daysInMonth($day->year, $day->month));
        $earning = DailyPay::dailyEarning($status, $dailySalary);
        $todaysEarnings = $earning['amount'] < 0 ? $earning['amount'] : max(0, $earning['amount']);

        return ['workMinutes' => $workMinutes, 'overtimeMinutes' => $overtimeMinutes, 'todaysEarnings' => $todaysEarnings];
    }

    /**
     * Late mark for a check-in: after office.work_start (10:15 IST) or the shift start, plus grace.
     * Weekly-off days (setting weekly_off.days) are never late.
     *
     * @return array{0:bool,1:int} [isLate, lateMinutes]
     */
    private function lateFor(string $companyId, CarbonImmutable $checkInAt, ?\App\Models\Shift $shift): array
    {
        $weeklyOff = (array) $this->setting($companyId, 'weekly_off.days', [0]);
        if (in_array(Tz::ist($checkInAt)->dayOfWeek, $weeklyOff, false) || ! $this->setting($companyId, 'attendance.late_mark_enabled', true)) {
            return [false, 0];
        }
        $startHm = $shift?->start_time ?? $this->setting($companyId, 'office.work_start', '10:15');
        $grace = $shift?->grace_minutes ?? $this->setting($companyId, 'office.grace_minutes', 0);
        $expectedStart = self::parseHm((string) $startHm, $checkInAt);
        if ($checkInAt->getTimestamp() <= $expectedStart->getTimestamp() + $grace * 60) {
            return [false, 0];
        }

        return [true, self::jsRound(($checkInAt->getTimestamp() - $expectedStart->getTimestamp()) / 60)];
    }

    /** Day status from worked hours (office.half_day_hours 4 / office.full_day_hours 8). */
    private function statusFromMinutes(string $companyId, int $minutes, bool $isLate): string
    {
        $hours = $minutes / 60;
        if ($hours < $this->setting($companyId, 'office.half_day_hours', 4)) {
            return 'A';
        }
        if ($hours < $this->setting($companyId, 'office.full_day_hours', 8)) {
            return 'HD';
        }

        return $isLate ? 'L' : 'P';
    }

    /** Scheduled shift end (office.work_end 18:30 or the shift's end) on the IST day of the check-in. */
    private function shiftEndFor(string $companyId, CarbonImmutable $checkInAt, ?\App\Models\Shift $shift): CarbonImmutable
    {
        $startHm = (string) ($shift?->start_time ?? $this->setting($companyId, 'office.work_start', '10:15'));
        $endHm = (string) ($shift?->end_time ?? $this->setting($companyId, 'office.work_end', '18:30'));
        $start = self::parseHm($startHm, $checkInAt);
        $end = self::parseHm($endHm, $checkInAt);

        return $end->getTimestamp() <= $start->getTimestamp() ? $end->addDay() : $end; // overnight shift
    }

    /** Auto checkout pays hours only up to the shift end, never overtime (rules §8). */
    private function cappedWorkMinutes(string $companyId, CarbonImmutable $checkInAt, CarbonImmutable $checkOutAt, ?\App\Models\Shift $shift): int
    {
        $end = min($checkOutAt->getTimestamp(), $this->shiftEndFor($companyId, $checkInAt, $shift)->getTimestamp());

        return max(0, self::jsRound(($end - $checkInAt->getTimestamp()) / 60));
    }

    /** Store the day's earning exactly as the MonthLedger computes it, so todays_earnings is never stale. */
    private function syncEarningFromLedger(AttendanceRecord $record): void
    {
        $d = Tz::utc($record->date);
        try {
            $ledger = app(MonthLedger::class)->forEmployee($record->company_id, $record->employee_id, $d->year, $d->month);
        } catch (\Throwable $e) {
            Log::warning("Ledger earning sync failed for record {$record->id}: {$e->getMessage()}");

            return;
        }
        foreach ($ledger['days'] as $day) {
            if ($day['date'] === $d->format('Y-m-d')) {
                if ($day['counted']) {
                    AttendanceRecord::where('id', $record->id)->update(['todays_earnings' => $day['earning']]);
                }

                return;
            }
        }
    }

    // ── marking ─────────────────────────────────────────────────────────────────

    public function mark(AuthUser $user, array $dto): array
    {
        if (! $user->employeeId) {
            throw new ApiException(403, 'No employee profile linked');
        }
        // Employee self punch: the server clock sets the time; a client punchedAt is ignored (rules §8).
        unset($dto['punchedAt']);
        $result = $this->markForEmployee($user->companyId, $user->employeeId, array_merge($dto, ['requireGps' => true]), $user->id, ['selfPunch' => true]);

        return [
            'record' => $this->withSignedSelfies(AttendancePrivacy::sanitizeAttendanceRecord($result['record']->toApi(), true)),
            'counter' => $result['counter'],
            'incentive' => $result['incentive'],
        ];
    }

    public function manualMark(AuthUser $user, array $dto): array
    {
        if (! $this->isAttendanceManager($user)) {
            throw new ApiException(403, 'Only HR and Super Admin can mark attendance for employees');
        }
        $emp = Employee::where('id', $dto['employeeId'])->where('company_id', $user->companyId)->where('is_active', true)->first();
        if (! $emp) {
            throw new ApiException(404, 'Employee not found');
        }

        return $this->markForEmployee($user->companyId, $dto['employeeId'], [
            'method' => $dto['method'] ?? 'MANUAL',
            'punchType' => $dto['punchType'],
            'punchedAt' => $dto['punchedAt'] ?? null,
            'latitude' => $dto['latitude'] ?? null,
            'longitude' => $dto['longitude'] ?? null,
            'address' => $dto['address'] ?? null,
            'mapsUrl' => $dto['mapsUrl'] ?? null,
            'deviceInfo' => $dto['note'] ?? 'HR manual mark',
            'requireGps' => false,
        ], $user->id, [
            'skipEnterprise' => true,
            'note' => $dto['note'] ?? null,
            'checkOutSource' => ($dto['punchType'] === 'OUT') ? AttendancePrivacy::HR_MANUAL : null,
        ]);
    }

    private function requiresEnterpriseCapture(array $dto): bool
    {
        return ($dto['requireGps'] ?? null) === true || in_array($dto['method'], ['SELFIE', 'WEB'], true);
    }

    private function assertEnterpriseCapture(array $dto): void
    {
        if (! isset($dto['selfieUrl']) || trim((string) $dto['selfieUrl']) === '') {
            throw new ApiException(400, 'Selfie is required to mark attendance');
        }
        if (! isset($dto['latitude']) || ! isset($dto['longitude'])) {
            throw new ApiException(400, 'GPS coordinates (latitude, longitude) are required to mark attendance');
        }
        if (empty($dto['address']) || trim((string) $dto['address']) === '') {
            throw new ApiException(400, 'Location permission denied or address unavailable; attendance cannot be submitted');
        }
    }

    /** @return array{record: AttendanceRecord, counter: ?EmployeeAttendanceCounter, incentive: array} */
    public function markForEmployee(string $companyId, string $employeeId, array $dto, ?string $actorId = null, array $opts = []): array
    {
        $skip = ! empty($opts['skipEnterprise']);
        $methods = $this->setting($companyId, 'attendance.methods_enabled', ['MANUAL', 'SELFIE', 'WEB']);
        if (! in_array($dto['method'], (array) $methods, true) && $dto['method'] !== 'BIOMETRIC') {
            throw new ApiException(400, "Method {$dto['method']} is not enabled");
        }

        $enterprise = ! $skip && $dto['method'] !== 'BIOMETRIC'
            && (($dto['requireGps'] ?? null) === true || ($dto['method'] !== 'MANUAL' && $this->requiresEnterpriseCapture($dto)));
        if ($enterprise) {
            $this->assertEnterpriseCapture($dto);
        }

        $lat = $dto['latitude'] ?? null;
        $lng = $dto['longitude'] ?? null;

        if (in_array($dto['method'], ['GEOFENCE', 'GPS'], true) && ($lat === null || $lng === null)) {
            throw new ApiException(400, 'GPS coordinates required');
        }

        if ($dto['method'] === 'GEOFENCE') {
            $gLat = $this->setting($companyId, 'attendance.geofence_lat', 0);
            $gLng = $this->setting($companyId, 'attendance.geofence_lng', 0);
            $radius = $this->setting($companyId, 'attendance.geofence_radius_m', 200);
            if ($gLat == 0 && $gLng == 0) {
                throw new ApiException(400, 'Geofence not configured in Company Settings');
            }
            $dist = self::haversineM((float) $lat, (float) $lng, (float) $gLat, (float) $gLng);
            if ($dist > $radius) {
                throw new ApiException(400, 'Outside geofence ('.self::jsRound($dist)."m > {$radius}m)");
            }
        }

        if ($dto['method'] === 'QR') {
            $secret = $this->setting($companyId, 'attendance.qr_secret', '');
            if (empty($dto['qrPayload']) || $dto['qrPayload'] !== $secret) {
                throw new ApiException(400, 'Invalid QR code');
            }
        }

        if ($dto['method'] === 'SELFIE' && empty($dto['selfieUrl']) && ! $skip) {
            throw new ApiException(400, 'Selfie URL required');
        }

        $mapsUrl = ! empty($dto['mapsUrl']) ? $dto['mapsUrl']
            : (($lat !== null && $lng !== null) ? AttendanceFormat::buildMapsUrl($lat, $lng) : null);

        $punchedAt = ! empty($dto['punchedAt']) ? Tz::parse($dto['punchedAt']) : CarbonImmutable::now('UTC');
        // The attendance day is the company (IST) calendar date of the punch, so a 00:30 IST punch is not filed on the previous day.
        $ist = Tz::ist($punchedAt);
        $day = CarbonImmutable::create($ist->year, $ist->month, $ist->day, 0, 0, 0, 'UTC');

        $weeklyOff = (array) $this->setting($companyId, 'weekly_off.days', [0]);
        $isWeeklyOff = in_array(Tz::ist($punchedAt)->dayOfWeek, $weeklyOff, false);

        $record = AttendanceRecord::where('employee_id', $employeeId)->where('date', Tz::dateKey($day))->first();
        $beforeJson = $record ? $this->recordSnapshot($record) : null;

        PayrollLock::assertOpen($companyId, $day);

        $punchType = $dto['punchType']
            ?? (! $record?->check_in_at ? 'IN' : ($record->check_out_at ? 'IN' : 'OUT'));

        if (! empty($opts['selfPunch']) && $punchType === 'IN' && $record) {
            if ($record->check_out_at) {
                throw new ApiException(400, 'Attendance for today is already closed');
            }
            if ($record->status_override) {
                throw new ApiException(400, 'Attendance for today was set by HR');
            }
        }

        if ($punchType === 'IN' && $record?->check_in_at && ! $record->check_out_at) {
            throw new ApiException(400, 'Already checked in. Check out first.');
        }

        if ($punchType === 'OUT') {
            if ($record?->check_out_at) {
                throw new ApiException(400, 'Already checked out.');
            }
            if (! $record?->check_in_at && ! $skip) {
                throw new ApiException(400, 'No check-in found. Mark IN first.');
            }
        }

        $outSource = $punchType === 'OUT'
            ? ($opts['checkOutSource'] ?? ($skip ? null : AttendancePrivacy::MANUAL_OUT))
            : null;

        if (isset($dto['selfieUrl'])) {
            $dto['selfieUrl'] = $this->ingestSelfie($companyId, $record?->id ?? (string) Str::uuid(), $punchType, $punchedAt, $dto['selfieUrl']);
        }

        $shift = $this->shiftFor($employeeId, $day);
        [$isLate, $lateMinutes] = $punchType === 'IN' ? $this->lateFor($companyId, $punchedAt, $shift) : [false, 0];

        $sourceNote = (string) json_encode([
            'address' => $dto['address'] ?? null,
            'deviceInfo' => $dto['deviceInfo'] ?? null,
            'accuracyM' => $dto['accuracyM'] ?? null,
            'note' => $opts['note'] ?? null,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (! $record) {
            $data = [
                'company_id' => $companyId, 'employee_id' => $employeeId, 'date' => $day,
                'status' => $isWeeklyOff ? 'WO' : 'P',
                'check_in_at' => $punchType === 'IN' ? $punchedAt : null,
                'check_out_at' => $punchType === 'OUT' ? $punchedAt : null,
                'check_out_source' => $outSource,
                'is_late' => $isLate, 'late_minutes' => $lateMinutes,
                'method' => $dto['method'], 'latitude' => $lat, 'longitude' => $lng,
                'selfie_url' => $dto['selfieUrl'] ?? null, 'source_note' => $sourceNote,
            ];
            $prefix = $punchType === 'IN' ? 'check_in_' : 'check_out_';
            $data += [
                $prefix.'latitude' => $lat, $prefix.'longitude' => $lng, $prefix.'address' => $dto['address'] ?? null,
                $prefix.'selfie_url' => $dto['selfieUrl'] ?? null, $prefix.'maps_url' => $mapsUrl,
            ];
            $record = AttendanceRecord::create($data)->refresh();
        } else {
            $data = [
                'method' => $dto['method'],
                'latitude' => $lat ?? $record->latitude,
                'longitude' => $lng ?? $record->longitude,
                'selfie_url' => $dto['selfieUrl'] ?? $record->selfie_url,
                'source_note' => $sourceNote,
            ];
            if ($punchType === 'IN') {
                $data['check_in_at'] = $punchedAt;
                $data['is_late'] = $isLate;
                $data['late_minutes'] = $lateMinutes;
                $data['check_in_latitude'] = $lat ?? $record->check_in_latitude;
                $data['check_in_longitude'] = $lng ?? $record->check_in_longitude;
                $data['check_in_address'] = $dto['address'] ?? $record->check_in_address;
                $data['check_in_selfie_url'] = $dto['selfieUrl'] ?? $record->check_in_selfie_url;
                $data['check_in_maps_url'] = $mapsUrl ?? $record->check_in_maps_url;
                if ($record->status === 'A' && ! $record->status_override) {
                    $data['status'] = 'P';
                }
            } else {
                $data['check_out_at'] = $punchedAt;
                if ($outSource) {
                    $data['check_out_source'] = $outSource;
                }
                $data['check_out_latitude'] = $lat ?? $record->check_out_latitude;
                $data['check_out_longitude'] = $lng ?? $record->check_out_longitude;
                $data['check_out_address'] = $dto['address'] ?? $record->check_out_address;
                $data['check_out_selfie_url'] = $dto['selfieUrl'] ?? $record->check_out_selfie_url;
                $data['check_out_maps_url'] = $mapsUrl ?? $record->check_out_maps_url;

                if ($record->check_in_at) {
                    $provisional = self::jsRound(($punchedAt->getTimestamp() - $record->check_in_at->getTimestamp()) / 60);
                    // A status set by SA/HR is kept exactly (rules §3).
                    $status = $record->status_override ? $record->status : $this->statusFromMinutes($companyId, $provisional, (bool) $record->is_late);
                    $c = $this->computeOvertimeAndEarnings($companyId, $employeeId, $day, $punchedAt, Tz::utc($record->check_in_at), $status, $shift);
                    $data['work_minutes'] = $c['workMinutes'];
                    $data['overtime_minutes'] = $c['overtimeMinutes'];
                    $data['todays_earnings'] = $c['todaysEarnings'];
                    $data['status'] = $status;
                }
            }
            $record->update($data);
            $record->refresh();
        }

        if ($punchType === 'OUT' && $record->check_in_at && $record->check_out_at && $record->work_minutes === null) {
            $c = $this->computeOvertimeAndEarnings($companyId, $employeeId, $day, $punchedAt, Tz::utc($record->check_in_at), $record->status, $shift);
            $record->update(['work_minutes' => $c['workMinutes'], 'overtime_minutes' => $c['overtimeMinutes'], 'todays_earnings' => $c['todaysEarnings']]);
            $record->refresh();
        }

        AttendancePunch::create([
            'company_id' => $companyId, 'employee_id' => $employeeId, 'record_id' => $record->id,
            'punched_at' => $punchedAt, 'punch_type' => $punchType, 'method' => $dto['method'],
            'latitude' => $lat, 'longitude' => $lng, 'accuracy_m' => $dto['accuracyM'] ?? null,
            'address' => $dto['address'] ?? null, 'maps_url' => $mapsUrl, 'qr_payload' => $dto['qrPayload'] ?? null,
            'selfie_url' => $dto['selfieUrl'] ?? null, 'device_info' => $dto['deviceInfo'] ?? null,
        ]);

        if ($punchType === 'IN' && $isLate) {
            $this->applyLateMark($companyId, $employeeId, $day);
            $record = AttendanceRecord::findOrFail($record->id);
        } elseif ($punchType === 'OUT' && $record->is_late) {
            // the hour rule just re-set the status: keep the month's 3rd/6th/9th late → HD cycle
            $this->reapplyLateConversionsForMonth($companyId, $employeeId, $day->year, $day->month);
            $record = AttendanceRecord::findOrFail($record->id);
        }

        $this->writeAttendanceAudit($companyId, $record->id, $employeeId, $actorId, $punchType === 'IN' ? 'MARK_IN' : 'MARK_OUT', $beforeJson, $this->recordSnapshot($record), $opts['note'] ?? null);

        if ($actorId) {
            Audit::log($companyId, 'CREATE', 'AttendancePunch', $record->id, $actorId, ['method' => $dto['method'], 'punchType' => $punchType, 'isLate' => $isLate]);
        }

        $counter = EmployeeAttendanceCounter::where('employee_id', $employeeId)->first();
        $incentive = $this->incentiveEligibility($companyId, $employeeId, $day->year, $day->month);

        return ['record' => $record, 'counter' => $counter, 'incentive' => $incentive];
    }

    /**
     * A late check-in: bump the employee's late-mark counter for the calendar month and re-run the
     * month's 3rd/6th/9th late → half-day cycle (rules §3). There is no "4th late → ULOB" rule.
     */
    private function applyLateMark(string $companyId, string $employeeId, CarbonImmutable $day): void
    {
        $start = CarbonImmutable::create($day->year, $day->month, 1, 0, 0, 0, 'UTC');
        $end = $start->endOfMonth()->startOfDay();
        $counter = EmployeeAttendanceCounter::where('employee_id', $employeeId)->first();

        $inWindow = $counter && $counter->window_start && $counter->window_end
            && Tz::dateKey($counter->window_start) === $start->format('Y-m-d')
            && Tz::dateKey($counter->window_end) === $end->format('Y-m-d');
        if (! $inWindow) {
            $vals = ['late_mark_count' => 1, 'ulob_count' => 0, 'window_start' => $start, 'window_end' => $end, 'last_reset_at' => $start];
            if ($counter) {
                $counter->update($vals);
            } else {
                EmployeeAttendanceCounter::create(['company_id' => $companyId, 'employee_id' => $employeeId] + $vals);
            }
        } else {
            DB::table('employee_attendance_counters')->where('id', $counter->id)
                ->increment('late_mark_count', 1, ['updated_at' => now('UTC')->format('Y-m-d H:i:s.v')]);
        }

        $this->reapplyLateConversionsForMonth($companyId, $employeeId, $day->year, $day->month);
    }

    /**
     * Incentive status shown to the employee, read from the MonthLedger (the same numbers payroll
     * uses): eligible, reasons and the month's late-mark count.
     */
    public function incentiveEligibility(string $companyId, string $employeeId, ?int $year = null, ?int $month = null, ?array $ledger = null): array
    {
        $now = Tz::ist(CarbonImmutable::now('UTC'));
        $y = $year ?? $now->year;
        $m = $month ?? $now->month;
        $enabled = (bool) $this->setting($companyId, 'incentive.enabled', true);
        $amount = $this->setting($companyId, 'incentive.amount', 0);
        $maxLate = $this->setting($companyId, 'incentive.max_late_marks', 2);

        $ledger ??= app(MonthLedger::class)->forEmployee($companyId, $employeeId, $y, $m);

        return [
            'year' => $y, 'month' => $m, 'enabled' => $enabled, 'amount' => $amount, 'maxLateMarks' => $maxLate,
            'currentLateMarks' => (int) $ledger['counts']['late'],
            'eligible' => (bool) $ledger['incentive']['eligible'],
            'reasons' => array_values($ledger['incentive']['reasons']),
        ];
    }

    // ── employee self views ─────────────────────────────────────────────────────

    public function mySummary(AuthUser $user, ?int $year = null, ?int $month = null): array
    {
        if (! $user->employeeId) {
            throw new ApiException(403, 'No employee profile');
        }
        $now = Tz::ist(now('UTC'));
        $y = $year ?? $now->year;
        $m = $month ?? $now->month;
        [$from, $to] = $this->monthRange($y, $m);

        $records = AttendanceRecord::where('employee_id', $user->employeeId)
            ->where('date', '>=', $from)->where('date', '<=', $to)->orderBy('date')->get();
        $counter = EmployeeAttendanceCounter::where('employee_id', $user->employeeId)->first();
        $ledger = app(MonthLedger::class)->forEmployee($user->companyId, $user->employeeId, $y, $m);
        $incentive = $this->incentiveEligibility($user->companyId, $user->employeeId, $y, $m, $ledger);
        $counts = [];
        foreach ($records as $r) {
            $counts[$r->status] = ($counts[$r->status] ?? 0) + 1;
        }

        return [
            'year' => $y, 'month' => $m,
            'records' => AttendancePrivacy::sanitizeAttendanceRecords($records->map->toApi()->all(), false),
            'counts' => (object) $counts, 'counter' => $counter, 'incentive' => $incentive,
            // Rolling 6-month ULOB count; warning from the 3rd (rules §4).
            'ulob' => ['inWindow' => $ledger['ulob']['inWindow'], 'warning' => $ledger['ulob']['warning'], 'windowMonths' => $ledger['ulob']['windowMonths']],
        ];
    }

    /** @return array{0:string,1:string} first and last date keys of the month */
    private function monthRange(int $y, int $m): array
    {
        $first = CarbonImmutable::create($y, $m, 1, 0, 0, 0, 'UTC');

        return [$first->format('Y-m-d'), $first->endOfMonth()->format('Y-m-d')];
    }

    public function myCalendar(AuthUser $user, ?int $year = null, ?int $month = null): array
    {
        if (! $user->employeeId) {
            throw new ApiException(403, 'No employee profile');
        }
        $now = CarbonImmutable::now('UTC');
        $nowIst = Tz::ist($now);
        $y = $year ?? $nowIst->year;
        $m = $month ?? $nowIst->month;
        [$from, $to] = $this->monthRange($y, $m);
        $daysInMonth = Tz::daysInMonth($y, $m);

        $records = AttendanceRecord::where('employee_id', $user->employeeId)
            ->where('date', '>=', $from)->where('date', '<=', $to)->orderBy('date')->get();
        $holidays = Holiday::where('company_id', $user->companyId)->where('date', '>=', $from)->where('date', '<=', $to)->get();
        $weeklyOff = (array) $this->setting($user->companyId, 'weekly_off.days', [0]);

        $recordByDate = [];
        foreach ($records as $r) {
            $recordByDate[Tz::dateKey($r->date)] = $r;
        }
        $holidayByDate = [];
        foreach ($holidays as $h) {
            $holidayByDate[Tz::dateKey($h->date)] = $h;
        }

        $todayKey = Tz::ist($now)->format('Y-m-d');
        $ledgerDays = collect(app(\App\Services\Ledger\MonthLedger::class)->forEmployee($user->companyId, $user->employeeId, $y, $m)['days'])->keyBy('date')->all();
        $days = [];
        $summary = ['present' => 0, 'absent' => 0, 'late' => 0, 'halfDays' => 0, 'paidLeaves' => 0, 'wfh' => 0,
            'holidays' => 0, 'weekOffs' => 0, 'ulob' => 0, 'od' => 0, 'totalWorkingDays' => 0];

        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dt = CarbonImmutable::create($y, $m, $d, 0, 0, 0, 'UTC');
            $key = $dt->format('Y-m-d');
            $dow = $dt->dayOfWeek;
            $holiday = $holidayByDate[$key] ?? null;
            $record = $recordByDate[$key] ?? null;
            $isWeekOff = in_array($dow, $weeklyOff, false);
            $isHoliday = (bool) $holiday;

            // Status comes from the month ledger (same rules as earnings/payroll): a past working
            // day with no entry is A, the late cycle and approved leave are applied, future days stay open.
            $ld = $ledgerDays[$key] ?? null;
            if ($ld && $ld['counted'] && $ld['status']) {
                $status = $ld['status'] === 'PH' ? 'H' : $ld['status'];
            } else {
                $status = $record?->status ?? 'NONE';
                if (! $record && $isHoliday) {
                    $status = 'H';
                } elseif (! $record && $isWeekOff) {
                    $status = 'WO';
                }
            }

            match ($status) {
                'P' => $summary['present']++,
                'A' => $summary['absent']++,
                'L' => (function () use (&$summary) {
                    $summary['late']++;
                    $summary['present']++;
                })(),
                'HD' => $summary['halfDays']++,
                'PL' => $summary['paidLeaves']++,
                'WFH' => $summary['wfh']++,
                'H' => $summary['holidays']++,
                'WO' => $summary['weekOffs']++,
                'ULOB' => $summary['ulob']++,
                'OD' => $summary['od']++,
                default => null,
            };
            if (! $isWeekOff && ! $isHoliday && ! in_array($status, ['WO', 'H', 'PL'], true)) {
                $summary['totalWorkingDays']++;
            }

            $row = [
                'date' => $key, 'dayOfWeek' => $dow, 'status' => $status, 'isToday' => $key === $todayKey,
                'isWeekOff' => $isWeekOff, 'isHoliday' => $isHoliday,
            ];
            if ($holiday) {
                $row['holidayName'] = $holiday->name;
            }
            $row += [
                'checkInAt' => $record?->check_in_at ? Tz::iso($record->check_in_at) : null,
                'checkOutAt' => $record?->check_out_at ? Tz::iso($record->check_out_at) : null,
                'checkOutSource' => $record?->check_out_source,
                'checkOutLabel' => AttendancePrivacy::checkOutSourceLabel($record?->check_out_source),
                'workMinutes' => $record?->work_minutes,
                'earning' => $ld['earning'] ?? null,
                'lateConverted' => $ld['lateConverted'] ?? false,
                'remarks' => $record?->correction_note
                    ?? (($record?->check_out_source === AttendancePrivacy::SYSTEM_LOGOUT) ? 'Auto Checkout' : null),
            ];
            $days[] = $row;
        }

        return ['year' => $y, 'month' => $m, 'days' => $days, 'summary' => $summary];
    }

    // ── HR views ────────────────────────────────────────────────────────────────

    /** @return array<string,array{hasIn:bool,hasOut:bool}> keyed "<employeeId>:<yyyy-mm-dd>" */
    private function selfiePresenceFlags(string $companyId, string $fromKey, string $toKey, array $employeeIds): array
    {
        $map = [];
        if (! $employeeIds) {
            return $map;
        }
        $rows = DB::table('attendance_records')
            ->selectRaw('employee_id, date::text AS date, (check_in_selfie_url IS NOT NULL OR selfie_url IS NOT NULL) AS has_in, (check_out_selfie_url IS NOT NULL) AS has_out')
            ->where('company_id', $companyId)->where('date', '>=', $fromKey)->where('date', '<=', $toKey)
            ->whereIn('employee_id', $employeeIds)->get();
        foreach ($rows as $r) {
            $map[$r->employee_id.':'.substr($r->date, 0, 10)] = ['hasIn' => (bool) $r->has_in, 'hasOut' => (bool) $r->has_out];
        }

        return $map;
    }

    private function listRecordPayload(array $rec, array $flags): array
    {
        $key = $rec['employeeId'].':'.substr((string) $rec['date'], 0, 10);

        return array_merge($rec, [
            'checkOutLabel' => AttendancePrivacy::checkOutSourceLabel($rec['checkOutSource'] ?? null),
            'hasCheckInSelfie' => $flags[$key]['hasIn'] ?? false,
            'hasCheckOutSelfie' => $flags[$key]['hasOut'] ?? false,
            'checkInSelfieUrl' => null, 'checkOutSelfieUrl' => null, 'selfieUrl' => null,
        ]);
    }

    public function console(string $companyId, string $date): array
    {
        $day = Tz::dateOnly(Tz::parse($date));
        $key = Tz::dateKey($day);
        $employees = Employee::where('company_id', $companyId)->where('is_active', true)->orderBy('employee_code')->get(self::EMP_BRIEF);
        $records = AttendanceRecord::where('company_id', $companyId)->where('date', $key)->get(self::LIST_COLUMNS);
        $flags = $this->selfiePresenceFlags($companyId, $key, $key, $employees->pluck('id')->all());
        $byEmp = $records->keyBy('employee_id');

        return $employees->map(function ($e) use ($byEmp, $flags) {
            $rec = $byEmp->get($e->id);

            return ['employee' => $e->toApi(), 'record' => $rec ? $this->listRecordPayload($rec->toApi(), $flags) : null];
        })->all();
    }

    public function monthlyGrid(string $companyId, int $year, int $month): array
    {
        [$from, $to] = $this->monthRange($year, $month);
        $employees = Employee::where('company_id', $companyId)->where('is_active', true)->orderBy('employee_code')
            ->get(['id', 'employee_code', 'first_name', 'last_name']);
        $records = AttendanceRecord::where('company_id', $companyId)->where('date', '>=', $from)->where('date', '<=', $to)
            ->get(array_merge(self::LIST_COLUMNS, ['company_id']));
        $flags = $this->selfiePresenceFlags($companyId, $from, $to, $employees->pluck('id')->all());

        return [
            'year' => $year, 'month' => $month,
            'employees' => $employees->map->toApi()->all(),
            'records' => $records->map(fn ($r) => $this->listRecordPayload($r->toApi(), $flags))->all(),
        ];
    }

    /**
     * Excel-style attendance sheet rows for one employee (or every active employee for HR).
     * Status, earnings and running total come from MonthLedger so the screen matches the workbook
     * and payroll; this only adds times, locations and selfie flags from the records.
     */
    public function attendanceSheet(AuthUser $user, array $opts): array
    {
        $year = $opts['year'];
        $month = $opts['month'];
        $employeeId = $opts['employeeId'] ?? null;

        if (! $this->isHr($user)) {
            if (! $user->employeeId) {
                throw new ApiException(403, 'No employee profile');
            }
            $employeeId = $user->employeeId;
        }

        [$from, $to] = $this->monthRange($year, $month);

        $empQ = Employee::where('company_id', $user->companyId);
        $employeeId ? $empQ->where('id', $employeeId) : $empQ->where('is_active', true);
        $employees = $empQ->orderBy('employee_code')->get(['id', 'employee_code', 'first_name', 'last_name', 'department', 'designation']);
        if ($employeeId && $employees->isEmpty()) {
            throw new ApiException(404, 'Employee not found');
        }

        $empIds = $employees->pluck('id')->all();
        $records = $empIds ? AttendanceRecord::where('company_id', $user->companyId)->where('date', '>=', $from)->where('date', '<=', $to)
            ->whereIn('employee_id', $empIds)->orderBy('employee_id')->orderBy('date')->get(self::LIST_COLUMNS) : collect();
        $selfieFlags = $this->selfiePresenceFlags($user->companyId, $from, $to, $empIds);
        $byEmpDate = [];
        foreach ($records as $r) {
            $byEmpDate[$r->employee_id.':'.Tz::dateKey($r->date)] = $r;
        }
        $ledgers = [];
        foreach ($empIds ? app(\App\Services\Ledger\MonthLedger::class)->forCompany($user->companyId, $year, $month, $empIds) : [] as $l) {
            $ledgers[$l['employee']['id']] = $l;
        }

        $privileged = $this->isHr($user);
        $rows = [];

        foreach ($employees as $emp) {
            $showGeo = $privileged || ($user->employeeId && $emp->id === $user->employeeId);
            $ledger = $ledgers[$emp->id];
            $dailySalary = $ledger['dailySalary'];
            $runningTotal = $dailySalary === null ? null : 0;

            foreach ($ledger['days'] as $day) {
                $key = $day['date'];
                $record = $byEmpDate[$emp->id.':'.$key] ?? null;
                $outLabel = AttendancePrivacy::checkOutSourceLabel($record?->check_out_source);
                $inLoc = $showGeo
                    ? AttendanceFormat::shortLocation($record?->check_in_address, $record?->check_in_latitude, $record?->check_in_longitude)
                    : '—';
                if (! $showGeo) {
                    $outLoc = $outLabel === 'Auto Checkout' ? 'Auto Checkout' : '—';
                } else {
                    $short = AttendanceFormat::shortLocation($record?->check_out_address, $record?->check_out_latitude, $record?->check_out_longitude);
                    $outLoc = $short !== '—' ? $short : ($outLabel === 'Auto Checkout' ? 'Auto Checkout' : '—');
                }

                $earning = $day['counted'] ? $day['earning'] : null;
                if ($earning !== null) {
                    $runningTotal = Money::toNumber(Money::add($runningTotal, $earning));
                }
                $workMins = $day['workMinutes'];
                $otMins = (int) $day['overtimeMinutes'];

                $flag = $selfieFlags[$emp->id.':'.$key] ?? null;
                $rows[] = [
                    'employeeId' => $emp->id, 'employeeCode' => $emp->employee_code,
                    'employeeName' => $emp->first_name.($emp->last_name ? ' '.$emp->last_name : ''),
                    'date' => $key, 'dayName' => $day['dayName'], 'holidayName' => $day['holidayName'], 'holidayType' => $day['holidayType'],
                    'isPaid' => $day['counted'] && $day['fraction'] > 0,
                    'inTime' => AttendanceFormat::formatTime($record?->check_in_at), 'inLocation' => $inLoc,
                    'outTime' => AttendanceFormat::formatTime($record?->check_out_at), 'outLocation' => $outLoc,
                    'status' => $day['counted'] ? $day['status'] : $day['expectedStatus'],
                    'statusLabel' => $day['counted'] ? $day['statusLabel'] : null,
                    'workingHours' => AttendanceFormat::formatMinutes($workMins),
                    'overtime' => AttendanceFormat::formatMinutes($otMins > 0 ? $otMins : null),
                    'dailySalary' => $dailySalary, 'todaysEarnings' => $earning, 'runningTotal' => $runningTotal,
                    'hasCheckInSelfie' => $showGeo ? ($flag['hasIn'] ?? false) : false,
                    'hasCheckOutSelfie' => $showGeo ? ($flag['hasOut'] ?? false) : false,
                    'checkInSelfieUrl' => null, 'checkOutSelfieUrl' => null,
                    'checkInMapsUrl' => $showGeo ? ($record?->check_in_maps_url) : null,
                    'checkOutMapsUrl' => $showGeo ? ($record?->check_out_maps_url) : null,
                    'checkInLatitude' => $showGeo ? ($record?->check_in_latitude) : null,
                    'checkInLongitude' => $showGeo ? ($record?->check_in_longitude) : null,
                    'checkOutLatitude' => $showGeo ? ($record?->check_out_latitude) : null,
                    'checkOutLongitude' => $showGeo ? ($record?->check_out_longitude) : null,
                    'workMinutes' => $workMins, 'overtimeMinutes' => $otMins,
                    'checkOutSource' => $record?->check_out_source, 'checkOutLabel' => $outLabel,
                    'isLate' => $day['isLate'], 'lateMinutes' => $day['lateMinutes'],
                    'lateNo' => $day['lateNo'], 'lateConverted' => $day['lateConverted'],
                    'missingCheckout' => $day['missingCheckout'] || ($day['open'] && $key < \App\Services\Ledger\MonthLedger::todayKey()),
                    'paid' => $day['paid'], 'counted' => $day['counted'], 'source' => $day['source'],
                    'department' => $emp->department, 'designation' => $emp->designation, 'grossMonthly' => $ledger['grossMonthly'],
                ];
            }
        }

        return ['year' => $year, 'month' => $month, 'employeeId' => $employeeId, 'rows' => $rows];
    }

    /**
     * Monthly attendance + payroll workbook (App\Services\Reports\MonthlyWorkbook), built from MonthLedger.
     * @return array{filename:string,content:string,contentType:string}
     */
    public function exportSheetExcel(AuthUser $user, array $opts): array
    {
        if ($opts['scope'] === 'all' && ! $this->isHr($user)) {
            throw new ApiException(403, 'Only Admin, HR, and Super Admin can export all employees');
        }
        if ($opts['scope'] === 'one' && empty($opts['employeeId']) && $this->isHr($user)) {
            throw new ApiException(400, 'Select an employee to export');
        }
        if (! $this->isHr($user)) {
            if (! $user->employeeId) {
                throw new ApiException(403, 'No employee profile');
            }
            $opts['employeeId'] = $user->employeeId;
        }

        $reports = app(\App\Services\Reports\AttendanceReports::class);
        $all = $opts['scope'] === 'all';
        $ledgers = $reports->ledgers($user->companyId, $opts['year'], $opts['month'], $all ? null : $opts['employeeId']);
        $run = $all ? $reports->payrollRun($user->companyId, $opts['year'], $opts['month']) : null;
        $companyName = \App\Services\Reports\ReportFormat::companyName($user->companyId);

        $content = (new \App\Services\Reports\MonthlyWorkbook)->build($companyName, $opts['year'], $opts['month'], $ledgers, $run);

        $ym = sprintf('%d-%02d', $opts['year'], $opts['month']);
        $first = $ledgers[0]['employee']['code'] ?? 'employee';
        $filename = $all
            ? "attendance-payroll-all-{$ym}.xlsx"
            : 'attendance-payroll-'.preg_replace('/[^\w.-]+/', '_', (string) $first)."-{$ym}.xlsx";

        return [
            'filename' => $filename, 'content' => $content,
            'contentType' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];
    }

    /**
     * Month-scoped late -> half-day cycle (every Nth late mark becomes HD at 50% pay) and
     * earnings recalculation. Never touches photos / locations.
     */
    public function reapplyLateConversionsForMonth(string $companyId, string $employeeId, int $year, int $month): void
    {
        $lateToHalf = max(1, (int) $this->setting($companyId, 'attendance.late_marks_to_half_day', 3));
        $fullHours = $this->setting($companyId, 'office.full_day_hours', 8);
        $halfHours = $this->setting($companyId, 'office.half_day_hours', 4);
        [$from, $to] = $this->monthRange($year, $month);
        $daysInMonth = Tz::daysInMonth($year, $month);

        $records = AttendanceRecord::where('company_id', $companyId)->where('employee_id', $employeeId)
            ->where('date', '>=', $from)->where('date', '<=', $to)->orderBy('date')->get();

        $dailySalary = DailyPay::dailySalary($this->grossMonthly($employeeId) ?? 0, $daysInMonth);
        $cycleMutable = ['P', 'L', 'HD'];

        $lateCount = 0;
        foreach ($records as $rec) {
            $nextStatus = $rec->status;
            $hours = ($rec->work_minutes ?? 0) / 60;
            $hoursBasedHd = (bool) $rec->check_out_at && $hours >= $halfHours && $hours < $fullHours;
            $fullDayHours = (bool) $rec->check_out_at && $hours >= $fullHours;

            if ($rec->status_override) {
                // A day SA/HR set by hand keeps exactly that status (rules §3); its late mark still
                // counts in the month's cycle, as in the MonthLedger.
                if ($rec->is_late && in_array($rec->status, $cycleMutable, true)) {
                    $lateCount++;
                }

                continue;
            }

            if ($rec->is_late && in_array($rec->status, $cycleMutable, true)) {
                $lateCount++;
                $shouldConvert = $lateCount % $lateToHalf === 0;
                $nextStatus = ($shouldConvert || $hoursBasedHd) ? 'HD' : 'L';
            } elseif (in_array($rec->status, $cycleMutable, true)) {
                if ($rec->status === 'HD' && $fullDayHours && ! $hoursBasedHd) {
                    $nextStatus = 'P';
                } elseif ($rec->status === 'L' && $fullDayHours) {
                    $nextStatus = 'P';
                } elseif ($hoursBasedHd) {
                    $nextStatus = 'HD';
                }
            }

            $todaysEarnings = Money::toNumberOrNull($rec->todays_earnings);
            if ($rec->check_in_at && $rec->check_out_at) {
                $todaysEarnings = DailyPay::dailyEarning($nextStatus, $dailySalary)['amount'];
            } elseif (! $rec->check_in_at && ($nextStatus === 'A' || $nextStatus === 'ULOB')) {
                $todaysEarnings = DailyPay::dailyEarning($nextStatus, $dailySalary)['amount'];
            } elseif ($rec->check_in_at && ! $rec->check_out_at && $nextStatus === 'HD') {
                $todaysEarnings = DailyPay::dailyEarning('HD', $dailySalary)['amount'];
            }

            $statusChanged = $nextStatus !== $rec->status;
            $earnChanged = $todaysEarnings !== null
                && ($rec->todays_earnings === null || ! Money::round2($rec->todays_earnings)->isEqualTo(Money::round2($todaysEarnings)));

            if ($statusChanged || $earnChanged) {
                $data = [];
                if ($statusChanged) {
                    $data['status'] = $nextStatus;
                }
                if ($earnChanged || $statusChanged) {
                    $data['todays_earnings'] = $todaysEarnings;
                }
                $rec->update($data);
            }
        }
    }

    public function reapplyLateConversionsForCompanyMonth(string $companyId, int $year, int $month): array
    {
        [$from, $to] = $this->monthRange($year, $month);
        $ids = DB::table('attendance_records')->where('company_id', $companyId)->where('date', '>=', $from)->where('date', '<=', $to)
            ->distinct()->pluck('employee_id');
        $processed = 0;
        foreach ($ids as $id) {
            $this->reapplyLateConversionsForMonth($companyId, $id, $year, $month);
            $processed++;
        }
        Log::info(sprintf('Late-cycle recalculation complete for %d-%02d: %d employee(s)', $year, $month, $processed));

        return ['year' => $year, 'month' => $month, 'employeesProcessed' => $processed];
    }

    public function recordDetail(AuthUser $user, string $employeeId, string $date): array
    {
        $this->assertEmployeeScope($user, $employeeId);
        $privileged = $this->isHr($user);
        $showGeo = $privileged || ($user->employeeId && $employeeId === $user->employeeId);
        $emp = Employee::where('id', $employeeId)->where('company_id', $user->companyId)->first(['id', 'employee_code', 'first_name', 'last_name']);
        if (! $emp) {
            throw new ApiException(404, 'Employee not found');
        }

        $day = Tz::dateOnly(Tz::parse($date));
        $record = AttendanceRecord::where('employee_id', $employeeId)->where('date', Tz::dateKey($day))->first();

        $recArr = null;
        $punches = [];
        $auditLogs = [];
        if ($record) {
            $punches = AttendancePunch::where('record_id', $record->id)->orderBy('punched_at')
                ->get(['id', 'punched_at', 'punch_type', 'method', 'latitude', 'longitude', 'accuracy_m', 'address', 'maps_url', 'device_info', 'created_at'])
                ->map->toApi()->all();
            $auditLogs = $this->withActorNames(AttendanceAuditLog::where('record_id', $record->id)->orderBy('created_at')
                ->get(['id', 'action', 'note', 'created_at', 'actor_id', 'before_json', 'after_json'])->map->toApi()->all());
            if (! $privileged) {
                // before/after snapshots are for SA/HR/Admin only
                $auditLogs = array_map(fn ($a) => array_merge($a, ['beforeJson' => null, 'afterJson' => null]), $auditLogs);
            }
            $recArr = $record->toApi();
            $recArr['punches'] = $punches;
            $recArr['auditLogs'] = $auditLogs;
        }

        $safeRecord = $recArr ? $this->withSignedSelfies(AttendancePrivacy::sanitizeAttendanceRecord($recArr, (bool) $showGeo)) : null;
        $outLabel = AttendancePrivacy::checkOutSourceLabel($record?->check_out_source);

        $formatted = null;
        if ($record) {
            if (! $showGeo) {
                $outLocation = $outLabel === 'System Logout' ? 'System Logout' : '—';
            } elseif ($record->check_out_source === AttendancePrivacy::SYSTEM_LOGOUT) {
                $outLocation = 'System Logout';
            } else {
                $outLocation = AttendanceFormat::shortLocation($record->check_out_address, $record->check_out_latitude, $record->check_out_longitude);
            }
            $formatted = [
                'inTime' => AttendanceFormat::formatTime($record->check_in_at),
                'outTime' => AttendanceFormat::formatTime($record->check_out_at),
                'inLocation' => $showGeo ? AttendanceFormat::shortLocation($record->check_in_address, $record->check_in_latitude, $record->check_in_longitude) : '—',
                'outLocation' => $outLocation,
                'workingHours' => AttendanceFormat::formatHoursClock(AttendanceFormat::workMinutesBetween($record->check_in_at, $record->check_out_at, $record->work_minutes)),
                'overtime' => AttendanceFormat::formatHoursClock($record->overtime_minutes ?? 0),
                'checkOutSource' => $record->check_out_source,
                'checkOutLabel' => $outLabel,
            ];
        }

        return [
            'employee' => $emp->toApi(),
            'date' => Tz::dateKey($day),
            'record' => $safeRecord,
            'punches' => $showGeo ? $punches : ($safeRecord['punches'] ?? []),
            'auditLogs' => $privileged ? $auditLogs : ($safeRecord['auditLogs'] ?? []),
            'formatted' => $formatted,
        ];
    }

    /** @return array<string,string> user id => display name (users.display_name, else the linked employee's name) */
    private function actorNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn ($v) => is_string($v) && $v !== '')));
        if (! $ids) {
            return [];
        }

        return DB::table('users as u')->leftJoin('employees as e', 'e.id', '=', 'u.employee_id')->whereIn('u.id', $ids)
            ->get(['u.id', 'u.display_name', 'u.login_id', 'e.first_name', 'e.last_name'])
            ->mapWithKeys(function ($r) {
                $emp = trim(($r->first_name ?? '').' '.($r->last_name ?? ''));
                $name = trim((string) $r->display_name) !== '' ? (string) $r->display_name : ($emp !== '' ? $emp : (string) $r->login_id);

                return [$r->id => $name];
            })->all();
    }

    /** Adds `actorName` ("System" for scheduler entries) so the UI can show "edited by X on <date/time>". */
    private function withActorNames(array $logs): array
    {
        $names = $this->actorNames(array_column($logs, 'actorId'));

        return array_map(fn (array $l) => $l + ['actorName' => ! empty($l['actorId']) ? ($names[$l['actorId']] ?? null) : 'System'], $logs);
    }

    public function auditLogs(AuthUser $user, array $opts): array
    {
        if (! $this->isHr($user) && ! empty($opts['employeeId']) && $opts['employeeId'] !== $user->employeeId) {
            throw new ApiException(403, 'Forbidden');
        }
        $employeeId = $this->isHr($user) ? ($opts['employeeId'] ?? null) : $user->employeeId;
        $q = AttendanceAuditLog::where('company_id', $user->companyId);
        if ($employeeId) {
            $q->where('employee_id', $employeeId);
        }
        if (! empty($opts['from'])) {
            $q->where('created_at', '>=', Tz::parse($opts['from']));
        }
        if (! empty($opts['to'])) {
            $q->where('created_at', '<=', Tz::parse($opts['to']));
        }

        return $this->withActorNames($q->orderByDesc('created_at')->limit(500)->get()->map->toApi()->all());
    }

    /** An edit time: full ISO date-time, or "HH:mm" on the record's date (company clock). */
    private function parseEditTime(string $value, CarbonImmutable $day): CarbonImmutable
    {
        if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim($value), $m)) {
            return CarbonImmutable::create($day->year, $day->month, $day->day, (int) $m[1], (int) $m[2], 0, Tz::business())->utc();
        }

        return Tz::parse($value);
    }

    /**
     * SA/HR edit of one day (rules §8). Any status; optional in/out times, late flag/minutes and a
     * note. A status sent here is final (status_override = true): the late cycle and the hour rules
     * never change it. Hours/overtime are recomputed from the times and todays_earnings from the
     * MonthLedger. Every edit is audit-logged with before/after; a payroll-approved month is locked.
     */
    public function correct(AuthUser $user, string $employeeId, string $date, array $dto): array
    {
        if (! $this->isHr($user)) {
            throw new ApiException(403, 'Only Admin, HR, and Super Admin can update attendance');
        }
        $day = Tz::dateOnly(Tz::parse($date));
        if (! Employee::where('id', $employeeId)->where('company_id', $user->companyId)->exists()) {
            throw new ApiException(404, 'Employee not found');
        }
        PayrollLock::assertOpen($user->companyId, $day);

        $existing = AttendanceRecord::where('employee_id', $employeeId)->where('date', Tz::dateKey($day))->first();
        $beforeJson = $existing ? $this->recordSnapshot($existing) : null;
        $noteText = $dto['correctionNote'] ?? $dto['note'] ?? null;
        $shift = $this->shiftFor($employeeId, $day);

        $oldIn = $existing?->check_in_at ? Tz::utc($existing->check_in_at) : null;
        $oldOut = $existing?->check_out_at ? Tz::utc($existing->check_out_at) : null;
        $newIn = ! empty($dto['checkInAt']) ? $this->parseEditTime((string) $dto['checkInAt'], $day) : null;
        $newOut = ! empty($dto['checkOutAt']) ? $this->parseEditTime((string) $dto['checkOutAt'], $day) : null;
        $inChanged = $newIn !== null && ($oldIn === null || $oldIn->getTimestamp() !== $newIn->getTimestamp());
        $outChanged = $newOut !== null && ($oldOut === null || $oldOut->getTimestamp() !== $newOut->getTimestamp());
        $checkInAt = $newIn ?? $oldIn;
        $checkOutAt = $newOut ?? $oldOut;
        if ($checkInAt && $checkOutAt && $checkOutAt->getTimestamp() <= $checkInAt->getTimestamp()) {
            throw new ApiException(400, 'Check-out time must be after check-in time');
        }

        $data = [];
        if ($inChanged) {
            $data['check_in_at'] = $newIn;
        }
        // Only a real change of the checkout time relabels it as an HR checkout (keeps SYSTEM_LOGOUT otherwise).
        $outSource = $existing?->check_out_source;
        if ($outChanged) {
            $data['check_out_at'] = $newOut;
            $data['check_out_source'] = $outSource = AttendancePrivacy::HR_MANUAL;
        }

        // Late flag: explicit wins; otherwise a changed check-in is re-checked against the reporting time.
        $isLate = (bool) ($existing?->is_late ?? false);
        $lateMinutes = (int) ($existing?->late_minutes ?? 0);
        if (isset($dto['isLate'])) {
            $isLate = (bool) $dto['isLate'];
            if (isset($dto['lateMinutes'])) {
                $lateMinutes = (int) $dto['lateMinutes'];
            } elseif (! $isLate) {
                $lateMinutes = 0;
            } elseif ($checkInAt && ($inChanged || $lateMinutes === 0)) {
                $lateMinutes = $this->lateFor($user->companyId, $checkInAt, $shift)[1];
            }
        } else {
            if ($inChanged) {
                [$isLate, $lateMinutes] = $this->lateFor($user->companyId, $newIn, $shift);
            }
            if (isset($dto['lateMinutes'])) {
                $lateMinutes = (int) $dto['lateMinutes'];
            }
        }
        $data['is_late'] = $isLate;
        $data['late_minutes'] = $lateMinutes;

        // Hours and overtime from the times (an auto checkout counts only up to the shift end, no overtime).
        $workMinutes = $existing?->work_minutes;
        if ($checkInAt && $checkOutAt && ($inChanged || $outChanged || $workMinutes === null)) {
            if ($outSource === AttendancePrivacy::SYSTEM_LOGOUT) {
                $workMinutes = $this->cappedWorkMinutes($user->companyId, $checkInAt, $checkOutAt, $shift);
                $data['overtime_minutes'] = 0;
            } else {
                $c = $this->computeOvertimeAndEarnings($user->companyId, $employeeId, $day, $checkOutAt, $checkInAt, 'P', $shift);
                $workMinutes = $c['workMinutes'];
                $data['overtime_minutes'] = $c['overtimeMinutes'];
            }
            $data['work_minutes'] = $workMinutes;
        }
        if (isset($dto['overtimeMinutes'])) {
            $data['overtime_minutes'] = (int) $dto['overtimeMinutes'];
        }

        // Status: one sent by SA/HR is final; otherwise keep it, or re-derive it from new hours.
        if (! empty($dto['status'])) {
            $status = $dto['status'];
            $data['status_override'] = true;
        } elseif ($existing) {
            $status = $existing->status;
            if (! $existing->status_override && ($inChanged || $outChanged) && $checkInAt && $checkOutAt) {
                $status = $this->statusFromMinutes($user->companyId, (int) $workMinutes, $isLate);
            }
        } else {
            $status = ($checkInAt && $checkOutAt) ? $this->statusFromMinutes($user->companyId, (int) $workMinutes, $isLate) : 'P';
        }
        $data['status'] = $status;

        foreach (['checkInAddress' => 'check_in_address', 'checkOutAddress' => 'check_out_address',
            'checkInMapsUrl' => 'check_in_maps_url', 'checkOutMapsUrl' => 'check_out_maps_url'] as $k => $col) {
            if (isset($dto[$k])) {
                $data[$col] = $dto[$k];
            }
        }
        if (isset($dto['checkInSelfieUrl'])) {
            $data['check_in_selfie_url'] = $this->ingestSelfie($user->companyId, $existing?->id ?? (string) Str::uuid(), 'IN', $day, $dto['checkInSelfieUrl']);
        }
        if (isset($dto['checkOutSelfieUrl'])) {
            $data['check_out_selfie_url'] = $this->ingestSelfie($user->companyId, $existing?->id ?? (string) Str::uuid(), 'OUT', $day, $dto['checkOutSelfieUrl']);
        }
        if (isset($dto['method'])) {
            $data['method'] = $dto['method'];
        }
        if ($noteText !== null) {
            $data['correction_note'] = $noteText;
        }
        $data['corrected_by'] = $user->id;

        if ($existing) {
            $existing->update($data);
            $record = $existing->refresh();
        } else {
            $record = AttendanceRecord::create([
                'company_id' => $user->companyId, 'employee_id' => $employeeId, 'date' => $day,
                'check_in_at' => $newIn, 'check_out_at' => $newOut, 'method' => $dto['method'] ?? 'MANUAL',
            ] + $data)->refresh();
        }

        $this->reapplyLateConversionsForMonth($user->companyId, $employeeId, $day->year, $day->month);
        if (isset($dto['todaysEarnings'])) {
            AttendanceRecord::where('id', $record->id)->update(['todays_earnings' => $dto['todaysEarnings']]);
        } else {
            $this->syncEarningFromLedger($record);
        }
        $refreshed = AttendanceRecord::find($record->id) ?? $record;

        $this->writeAttendanceAudit($user->companyId, $record->id, $employeeId, $user->id, 'CORRECT', $beforeJson, $this->recordSnapshot($refreshed), $noteText);
        Audit::log($user->companyId, 'UPDATE', 'AttendanceRecord', $record->id, $user->id, ['correction' => true, 'status' => $status]);

        return $this->withSignedSelfies(AttendancePrivacy::sanitizeAttendanceRecord($refreshed->toApi(), true));
    }

    public function counters(string $companyId): array
    {
        return EmployeeAttendanceCounter::where('company_id', $companyId)
            ->with(['employee' => fn ($q) => $q->select(['id', 'employee_code', 'first_name', 'last_name'])])
            ->get()->map->toApi()->all();
    }

    public function biometricDevices(string $companyId): array
    {
        return BiometricDevice::where('company_id', $companyId)->get()->map->toApi()->all();
    }

    public function biometricWebhook(string $companyId, array $dto): array
    {
        $expected = $this->setting($companyId, 'integrations.biometric_webhook_secret', '');
        $given = (string) ($dto['secret'] ?? '');
        $expected = (string) $expected;
        if ($expected === '' || ! hash_equals($expected, $given)) {
            throw new ApiException(403, 'Invalid biometric webhook secret');
        }

        $device = BiometricDevice::where('company_id', $companyId)->where('device_code', $dto['deviceCode'])->first();
        if ($device) {
            $device->update(['last_sync_at' => now('UTC'), 'is_online' => true]);
        }
        $emp = Employee::where('company_id', $companyId)->where('employee_code', $dto['employeeCode'])->where('is_active', true)->first();
        if (! $emp) {
            throw new ApiException(404, 'Employee code not found');
        }

        return $this->markForEmployee($companyId, $emp->id, [
            'method' => 'BIOMETRIC', 'punchedAt' => $dto['punchedAt'], 'punchType' => $dto['punchType'] ?? null,
            'deviceInfo' => $dto['deviceCode'],
        ], null, ['skipEnterprise' => true]);
    }

    public function teamAttendance(AuthUser $user, string $date): array
    {
        if (! $user->employeeId && ! $this->isHr($user)) {
            throw new ApiException(403, 'Forbidden');
        }
        $day = Tz::dateOnly(Tz::parse($date));
        $q = Employee::where('company_id', $user->companyId)->where('is_active', true);
        if (! $this->isHr($user)) {
            $q->where('reporting_to_id', $user->employeeId);
        }
        $team = $q->get(['id', 'employee_code', 'first_name', 'last_name']);
        $records = AttendanceRecord::where('company_id', $user->companyId)->where('date', Tz::dateKey($day))
            ->whereIn('employee_id', $team->pluck('id')->all())->get()->keyBy('employee_id');
        $privileged = $this->isHr($user);

        return $team->map(fn ($t) => [
            'employee' => $t->toApi(),
            'record' => $records->has($t->id)
                ? $this->withSignedSelfies(AttendancePrivacy::sanitizeAttendanceRecord($records->get($t->id)->toApi(), $privileged))
                : null,
        ])->all();
    }

    // ── 9:00 PM Asia/Kolkata auto checkout ──────────────────────────────────────

    /** Close open IN records whose 9 PM IST deadline has passed. Idempotent. */
    public function applySystemLogouts(?DateTimeInterface $now = null): array
    {
        $now = $now ? CarbonImmutable::instance($now) : CarbonImmutable::now('UTC');
        $open = AttendanceRecord::whereNotNull('check_in_at')->whereNull('check_out_at')->get();

        $closed = 0;
        foreach ($open as $rec) {
            if (! $rec->check_in_at || ! AttendancePrivacy::isDueForSystemLogout($rec->check_in_at, $now)) {
                continue;
            }
            try {
                if ($this->closeWithSystemLogout($rec, AttendancePrivacy::nextSystemLogoutAt($rec->check_in_at))) {
                    $closed++;
                }
            } catch (\Throwable $e) {
                Log::error("SYSTEM LOGOUT failed for record {$rec->id}: {$e->getMessage()}");
            }
        }

        return ['scanned' => $open->count(), 'closed' => $closed, 'at' => Tz::iso($now)];
    }

    private function closeWithSystemLogout(AttendanceRecord $rec, CarbonImmutable $logoutAt): bool
    {
        if (! $rec->check_in_at) {
            return false;
        }
        $addr = $rec->check_in_address;
        $autoAddress = ($addr !== null && trim($addr) !== '') ? trim($addr).' (Auto Checkout 9:00 PM)' : 'Auto Checkout at 9:00 PM';
        $autoMaps = $rec->check_in_maps_url
            ?? (($rec->check_in_latitude !== null && $rec->check_in_longitude !== null)
                ? AttendanceFormat::buildMapsUrl((float) $rec->check_in_latitude, (float) $rec->check_in_longitude) : null);

        $claimed = AttendanceRecord::where('id', $rec->id)->whereNull('check_out_at')->update([
            'check_out_at' => $logoutAt, 'check_out_source' => AttendancePrivacy::SYSTEM_LOGOUT,
            'check_out_latitude' => $rec->check_in_latitude, 'check_out_longitude' => $rec->check_in_longitude,
            'check_out_address' => $autoAddress, 'check_out_selfie_url' => null, 'check_out_maps_url' => $autoMaps,
        ]);
        if ($claimed === 0) {
            return false;
        }

        // Missing checkout: hours count only up to the shift end (18:30 or the shift's end), no
        // overtime; the status follows those hours unless SA/HR set it (rules §8).
        $day = Tz::utc($rec->date);
        $shift = $this->shiftFor($rec->employee_id, $day);
        $checkIn = Tz::utc($rec->check_in_at);
        $workMinutes = $this->cappedWorkMinutes($rec->company_id, $checkIn, $logoutAt, $shift);
        $status = $rec->status_override ? $rec->status : $this->statusFromMinutes($rec->company_id, $workMinutes, (bool) $rec->is_late);

        $fresh = AttendanceRecord::where('id', $rec->id)->first();
        $fresh->update([
            'work_minutes' => $workMinutes, 'overtime_minutes' => 0,
            'status' => $status, 'check_out_source' => AttendancePrivacy::SYSTEM_LOGOUT, 'check_out_address' => $autoAddress,
            'check_out_maps_url' => $autoMaps, 'check_out_latitude' => $rec->check_in_latitude, 'check_out_longitude' => $rec->check_in_longitude,
        ]);
        $this->reapplyLateConversionsForMonth($rec->company_id, $rec->employee_id, $day->year, $day->month);
        $this->syncEarningFromLedger($fresh);
        $earning = Money::toNumberOrNull(AttendanceRecord::where('id', $rec->id)->value('todays_earnings'));
        $c = ['workMinutes' => $workMinutes, 'overtimeMinutes' => 0, 'todaysEarnings' => $earning];

        AttendancePunch::create([
            'company_id' => $rec->company_id, 'employee_id' => $rec->employee_id, 'record_id' => $rec->id,
            'punched_at' => $logoutAt, 'punch_type' => 'OUT', 'method' => 'MANUAL',
            'latitude' => $rec->check_in_latitude, 'longitude' => $rec->check_in_longitude,
            'address' => $autoAddress, 'maps_url' => $autoMaps, 'device_info' => 'AUTO_CHECKOUT_9PM',
        ]);

        $this->writeAttendanceAudit($rec->company_id, $rec->id, $rec->employee_id, null, 'SYSTEM_LOGOUT', null, (string) json_encode([
            'checkOutAt' => Tz::iso($logoutAt), 'checkOutSource' => AttendancePrivacy::SYSTEM_LOGOUT,
            'workMinutes' => $c['workMinutes'], 'overtimeMinutes' => $c['overtimeMinutes'], 'todaysEarnings' => $c['todaysEarnings'],
        ], JSON_UNESCAPED_SLASHES), 'Auto Checkout at 9:00 PM');

        Log::info("Auto Checkout applied for employee {$rec->employee_id} record {$rec->id} at ".Tz::iso($logoutAt));

        return true;
    }
}
