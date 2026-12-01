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

    // ── marking ─────────────────────────────────────────────────────────────────

    public function mark(AuthUser $user, array $dto): array
    {
        if (! $user->employeeId) {
            throw new ApiException(403, 'No employee profile linked');
        }
        $result = $this->markForEmployee($user->companyId, $user->employeeId, array_merge($dto, ['requireGps' => true]), $user->id);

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
        $day = Tz::dateOnly($punchedAt);

        $weeklyOff = (array) $this->setting($companyId, 'weekly_off.days', [0]);
        $isWeeklyOff = in_array(Tz::ist($punchedAt)->dayOfWeek, $weeklyOff, false);

        $record = AttendanceRecord::where('employee_id', $employeeId)->where('date', Tz::dateKey($day))->first();
        $beforeJson = $record ? $this->recordSnapshot($record) : null;

        $punchType = $dto['punchType']
            ?? (! $record?->check_in_at ? 'IN' : ($record->check_out_at ? 'IN' : 'OUT'));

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

        $workStart = $this->setting($companyId, 'office.work_start', '10:15');
        $grace = $this->setting($companyId, 'office.grace_minutes', 0);
        $lateEnabled = $this->setting($companyId, 'attendance.late_mark_enabled', true);

        $shift = $this->shiftFor($employeeId, $day);
        $startHm = $shift?->start_time ?? $workStart;
        $shiftGrace = $shift?->grace_minutes ?? $grace;
        $expectedStart = self::parseHm((string) $startHm, $punchedAt);
        $graceEnd = $expectedStart->getTimestamp() + $shiftGrace * 60;

        $isLate = false;
        $lateMinutes = 0;
        if ($punchType === 'IN' && $lateEnabled && $punchedAt->getTimestamp() > $graceEnd && ! $isWeeklyOff) {
            $isLate = true;
            $lateMinutes = self::jsRound(($punchedAt->getTimestamp() - $expectedStart->getTimestamp()) / 60);
        }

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
                if ($record->status === 'A') {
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
                    $halfHours = $this->setting($companyId, 'office.half_day_hours', 4);
                    $fullHours = $this->setting($companyId, 'office.full_day_hours', 8);
                    $hours = $provisional / 60;
                    if ($hours < $halfHours) {
                        $status = 'A';
                    } elseif ($hours < $fullHours) {
                        $status = 'HD';
                    } else {
                        $status = $record->is_late ? 'L' : 'P';
                    }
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
        }

        $this->writeAttendanceAudit($companyId, $record->id, $employeeId, $actorId, $punchType === 'IN' ? 'MARK_IN' : 'MARK_OUT', $beforeJson, $this->recordSnapshot($record), $opts['note'] ?? null);

        if ($actorId) {
            Audit::log($companyId, 'CREATE', 'AttendancePunch', $record->id, $actorId, ['method' => $dto['method'], 'punchType' => $punchType, 'isLate' => $isLate]);
        }

        $counter = EmployeeAttendanceCounter::where('employee_id', $employeeId)->first();
        $incentive = $this->incentiveEligibility($companyId, $employeeId);

        return ['record' => $record, 'counter' => $counter, 'incentive' => $incentive];
    }

    private function applyLateMark(string $companyId, string $employeeId, CarbonImmutable $day): void
    {
        $windowMonths = (int) $this->setting($companyId, 'attendance.ulob_window_months', 6);
        $ulobThreshold = $this->setting($companyId, 'attendance.ulob_threshold', 4);
        $lateToHalf = $this->setting($companyId, 'attendance.late_marks_to_half_day', 3);

        $counter = EmployeeAttendanceCounter::where('employee_id', $employeeId)->first();

        if (! $counter || $day->getTimestamp() > $counter->window_end->getTimestamp()) {
            $start = Tz::dateOnly($day);
            $end = CarbonImmutable::instance((new \DateTime($start->format('Y-m-d H:i:s'), new \DateTimeZone('UTC')))->modify("+{$windowMonths} months"))->utc();
            $vals = ['late_mark_count' => 1, 'ulob_count' => 0, 'window_start' => $start, 'window_end' => $end, 'last_reset_at' => $start];
            if ($counter) {
                $counter->update($vals);
            } else {
                $counter = EmployeeAttendanceCounter::create(['company_id' => $companyId, 'employee_id' => $employeeId] + $vals);
            }
            $counter->refresh();
        } else {
            DB::table('employee_attendance_counters')->where('id', $counter->id)
                ->increment('late_mark_count', 1, ['updated_at' => now('UTC')->format('Y-m-d H:i:s.v')]);
            $counter->refresh();
        }

        $dateKey = Tz::dateKey($day);
        if ($counter->late_mark_count > 0 && $lateToHalf != 0 && $counter->late_mark_count % (int) $lateToHalf === 0) {
            AttendanceRecord::where('employee_id', $employeeId)->where('date', $dateKey)->update(['status' => 'HD']);
        }

        if ($counter->late_mark_count >= $ulobThreshold) {
            DB::table('employee_attendance_counters')->where('id', $counter->id)
                ->update(['ulob_count' => DB::raw('ulob_count + 1'), 'late_mark_count' => 0, 'updated_at' => now('UTC')->format('Y-m-d H:i:s.v')]);
            AttendanceRecord::where('employee_id', $employeeId)->where('date', $dateKey)->update(['status' => 'ULOB']);
        }

        $this->reapplyLateConversionsForMonth($companyId, $employeeId, $day->year, $day->month);
    }

    public function incentiveEligibility(string $companyId, string $employeeId): array
    {
        $enabled = $this->setting($companyId, 'incentive.enabled', true);
        $amount = $this->setting($companyId, 'incentive.amount', 0);
        $maxLate = $this->setting($companyId, 'incentive.max_late_marks', 0);
        $counter = EmployeeAttendanceCounter::where('employee_id', $employeeId)->first();
        $late = $counter?->late_mark_count ?? 0;
        $eligible = (bool) $enabled && $late <= $maxLate;

        return ['enabled' => $enabled, 'amount' => $amount, 'maxLateMarks' => $maxLate, 'currentLateMarks' => $late, 'eligible' => $eligible];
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
        $incentive = $this->incentiveEligibility($user->companyId, $user->employeeId);
        $counts = [];
        foreach ($records as $r) {
            $counts[$r->status] = ($counts[$r->status] ?? 0) + 1;
        }

        return [
            'year' => $y, 'month' => $m,
            'records' => AttendancePrivacy::sanitizeAttendanceRecords($records->map->toApi()->all(), false),
            'counts' => (object) $counts, 'counter' => $counter, 'incentive' => $incentive,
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

        $todayKey = Tz::dateKey(Tz::dateOnly($now));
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

            $status = $record?->status ?? 'NONE';
            if (! $record && $isHoliday) {
                $status = 'H';
            } elseif (! $record && $isWeekOff) {
                $status = 'WO';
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

    /** Excel-style attendance sheet rows for one employee (or every active employee for HR). */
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
        $payrollByEmp = $empIds ? DB::table('employee_payroll_configs')->whereIn('employee_id', $empIds)->pluck('gross_monthly', 'employee_id')->all() : [];
        $holidayRows = Holiday::where('company_id', $user->companyId)
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('date', '>=', $from)->where('date', '<=', $to))->orWhere('repeat_yearly', true))
            ->orderBy('date')->get();
        $selfieFlags = $this->selfiePresenceFlags($user->companyId, $from, $to, $empIds);

        $dayNames = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $byEmpDate = [];
        foreach ($records as $r) {
            $byEmpDate[$r->employee_id.':'.Tz::dateKey($r->date)] = $r;
        }
        $calendarHolidays = AttendanceCalendar::holidaysForMonth($holidayRows->map(fn ($h) => [
            'id' => $h->id, 'name' => $h->name, 'date' => Tz::dateKey($h->date), 'type' => $h->type, 'isPaid' => (bool) $h->is_paid,
            'systemTag' => $h->system_tag, 'dayStatus' => $h->day_status, 'repeatYearly' => (bool) $h->repeat_yearly,
        ])->all(), $year, $month);
        $holidayByDate = [];
        foreach ($calendarHolidays as $h) {
            $holidayByDate[AttendanceCalendar::toDateKey($h['date'])] = $h;
        }
        $lastSaturday = AttendanceCalendar::resolveLastSaturdayOff($year, $month, $calendarHolidays);
        $daysInMonth = Tz::daysInMonth($year, $month);

        $privileged = $this->isHr($user);
        $rows = [];

        foreach ($employees as $emp) {
            $showGeo = $privileged || ($user->employeeId && $emp->id === $user->employeeId);
            $grossMonthly = Money::toNumber($payrollByEmp[$emp->id] ?? 0);
            $dailySalary = Money::toNumber(DailyPay::dailySalary($grossMonthly, $daysInMonth));
            $runningTotal = 0;

            for ($d = 1; $d <= $daysInMonth; $d++) {
                $dt = CarbonImmutable::create($year, $month, $d, 0, 0, 0, 'UTC');
                $key = $dt->format('Y-m-d');
                $record = $byEmpDate[$emp->id.':'.$key] ?? null;
                $dayName = $dayNames[$dt->dayOfWeek];
                $cal = AttendanceCalendar::resolveCalendarDay([
                    'dateKey' => $key, 'utcDay' => $dt->dayOfWeek, 'holiday' => $holidayByDate[$key] ?? null,
                    'lastSaturday' => $lastSaturday, 'hasCheckIn' => (bool) $record?->check_in_at,
                ]);
                $outLabel = AttendancePrivacy::checkOutSourceLabel($record?->check_out_source);
                $hasCheckout = (bool) $record?->check_out_at;
                $workMins = $hasCheckout ? AttendanceFormat::workMinutesBetween($record?->check_in_at, $record?->check_out_at, $record?->work_minutes) : null;
                $otMins = $hasCheckout ? ($record?->overtime_minutes ?? 0) : 0;
                $inLoc = $showGeo
                    ? AttendanceFormat::shortLocation($record?->check_in_address, $record?->check_in_latitude, $record?->check_in_longitude)
                    : '—';
                if (! $showGeo) {
                    $outLoc = $outLabel === 'Auto Checkout' ? 'Auto Checkout' : '—';
                } else {
                    $short = AttendanceFormat::shortLocation($record?->check_out_address, $record?->check_out_latitude, $record?->check_out_longitude);
                    $outLoc = $short !== '—' ? $short : ($outLabel === 'Auto Checkout' ? 'Auto Checkout' : '—');
                }

                $preservedNoPunch = $record?->status && ! $record->check_in_at && $record->status !== 'A'
                    && in_array($record->status, ['PL', 'ULOB', 'OD', 'WFH', 'HD', 'H', 'PH', 'WO', 'L', 'P'], true);
                if ($record?->check_in_at) {
                    $status = $record->status;
                } elseif ($preservedNoPunch) {
                    $status = $record->status;
                } elseif ($cal['autoStatus']) {
                    $status = $cal['autoStatus'];
                } else {
                    $status = 'A';
                }

                $todaysEarnings = null;
                if ($record?->check_in_at && ! $hasCheckout) {
                    $todaysEarnings = null;
                } elseif ($preservedNoPunch) {
                    $todaysEarnings = Money::toNumber(DailyPay::dailyEarning($record->status, $dailySalary, ['holidayPaid' => $cal['paid']])['amount']);
                } elseif ($cal['autoStatus']) {
                    $todaysEarnings = $cal['paid']
                        ? Money::toNumber(DailyPay::dailyEarning($cal['autoStatus'], $dailySalary, ['holidayPaid' => $cal['paid']])['amount'])
                        : 0;
                } elseif ($record) {
                    $todaysEarnings = Money::toNumber(DailyPay::dailyEarning($record->status, $dailySalary, ['holidayPaid' => $cal['paid']])['amount']);
                }

                if ($todaysEarnings !== null) {
                    $runningTotal = Money::toNumber(Money::add($runningTotal, $todaysEarnings));
                }

                $flag = $selfieFlags[$emp->id.':'.$key] ?? null;
                $rows[] = [
                    'employeeId' => $emp->id, 'employeeCode' => $emp->employee_code,
                    'employeeName' => $emp->first_name.($emp->last_name ? ' '.$emp->last_name : ''),
                    'date' => $key, 'dayName' => $dayName, 'holidayName' => $cal['holidayName'], 'holidayType' => $cal['holidayType'],
                    'isPaid' => $cal['paid'],
                    'inTime' => AttendanceFormat::formatTime($record?->check_in_at), 'inLocation' => $inLoc,
                    'outTime' => AttendanceFormat::formatTime($record?->check_out_at), 'outLocation' => $outLoc,
                    'status' => $status,
                    'workingHours' => AttendanceFormat::formatMinutes($workMins),
                    'overtime' => AttendanceFormat::formatMinutes($otMins > 0 ? $otMins : null),
                    'dailySalary' => $dailySalary, 'todaysEarnings' => $todaysEarnings, 'runningTotal' => $runningTotal,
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
                    'isLate' => (bool) $record?->is_late, 'lateMinutes' => $record?->late_minutes ?? 0,
                    'department' => $emp->department, 'designation' => $emp->designation, 'grossMonthly' => $grossMonthly,
                ];
            }
        }

        return ['year' => $year, 'month' => $month, 'employeeId' => $employeeId, 'rows' => $rows];
    }

    /** Multi-sheet .xlsx of the attendance sheet. @return array{filename:string,content:string,contentType:string} */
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

        if ($opts['scope'] === 'one' && ! empty($opts['employeeId'])) {
            $this->reapplyLateConversionsForMonth($user->companyId, $opts['employeeId'], $opts['year'], $opts['month']);
        } elseif ($opts['scope'] === 'all') {
            $this->reapplyLateConversionsForCompanyMonth($user->companyId, $opts['year'], $opts['month']);
        }

        $sheet = $this->attendanceSheet($user, [
            'employeeId' => $opts['scope'] === 'all' ? null : ($opts['employeeId'] ?? null),
            'year' => $opts['year'], 'month' => $opts['month'],
        ]);

        $company = \App\Models\Company::find($user->companyId);
        $companyName = ($company?->legal_name ?: $company?->name) ?: 'Enhance IT Infrastructure (EITF)';
        $lateToHalf = max(1, (int) $this->setting($user->companyId, 'attendance.late_marks_to_half_day', 3));

        $content = SheetXlsx::build($companyName, $sheet['year'], $sheet['month'], $lateToHalf, $sheet['rows']);

        $ym = sprintf('%d-%02d', $sheet['year'], $sheet['month']);
        $first = $sheet['rows'][0]['employeeCode'] ?? 'employee';
        $filename = $opts['scope'] === 'all'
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

            if ($rec->is_late) {
                $lateCount++;
                $shouldConvert = $lateCount % $lateToHalf === 0;
                if (in_array($rec->status, $cycleMutable, true)) {
                    if ($shouldConvert) {
                        $nextStatus = 'HD';
                    } elseif ($hoursBasedHd) {
                        $nextStatus = 'HD';
                    } else {
                        $nextStatus = 'L';
                    }
                }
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
            $auditLogs = AttendanceAuditLog::where('record_id', $record->id)->orderBy('created_at')
                ->get(['id', 'action', 'note', 'created_at', 'actor_id'])->map->toApi()->all();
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

        return $q->orderByDesc('created_at')->limit(500)->get()->map->toApi()->all();
    }

    public function correct(AuthUser $user, string $employeeId, string $date, array $dto): array
    {
        if (! $this->isHr($user)) {
            throw new ApiException(403, 'Only Admin, HR, and Super Admin can update attendance');
        }
        $day = Tz::dateOnly(Tz::parse($date));
        if (! Employee::where('id', $employeeId)->where('company_id', $user->companyId)->exists()) {
            throw new ApiException(404, 'Employee not found');
        }

        $existing = AttendanceRecord::where('employee_id', $employeeId)->where('date', Tz::dateKey($day))->first();
        $beforeJson = $existing ? $this->recordSnapshot($existing) : null;

        $extra = [];
        if (isset($dto['overtimeMinutes'])) {
            $extra['overtime_minutes'] = $dto['overtimeMinutes'];
        }
        if (isset($dto['todaysEarnings'])) {
            $extra['todays_earnings'] = $dto['todaysEarnings'];
        }
        if (isset($dto['isLate'])) {
            $extra['is_late'] = $dto['isLate'];
            if ($dto['isLate'] === false && ! isset($dto['lateMinutes'])) {
                $extra['late_minutes'] = 0;
            }
        }
        if (isset($dto['lateMinutes'])) {
            $extra['late_minutes'] = $dto['lateMinutes'];
        }
        foreach (['checkInAddress' => 'check_in_address', 'checkOutAddress' => 'check_out_address',
            'checkInMapsUrl' => 'check_in_maps_url', 'checkOutMapsUrl' => 'check_out_maps_url'] as $k => $col) {
            if (isset($dto[$k])) {
                $extra[$col] = $dto[$k];
            }
        }
        if (isset($dto['checkInSelfieUrl'])) {
            $extra['check_in_selfie_url'] = $this->ingestSelfie($user->companyId, $existing?->id ?? (string) Str::uuid(), 'IN', $day, $dto['checkInSelfieUrl']);
        }
        if (isset($dto['checkOutSelfieUrl'])) {
            $extra['check_out_selfie_url'] = $this->ingestSelfie($user->companyId, $existing?->id ?? (string) Str::uuid(), 'OUT', $day, $dto['checkOutSelfieUrl']);
        }
        if (! empty($dto['checkOutAt'])) {
            $extra['check_out_source'] = AttendancePrivacy::HR_MANUAL;
        }
        if (isset($dto['method'])) {
            $extra['method'] = $dto['method'];
        }
        if (! empty($dto['checkInAt'])) {
            $extra['check_in_at'] = Tz::parse($dto['checkInAt']);
        }
        if (! empty($dto['checkOutAt'])) {
            $extra['check_out_at'] = Tz::parse($dto['checkOutAt']);
        }

        $checkInAt = ! empty($dto['checkInAt']) ? Tz::parse($dto['checkInAt']) : ($existing?->check_in_at ? Tz::utc($existing->check_in_at) : null);
        $checkOutAt = ! empty($dto['checkOutAt']) ? Tz::parse($dto['checkOutAt']) : ($existing?->check_out_at ? Tz::utc($existing->check_out_at) : null);
        if ($checkInAt && $checkOutAt && ! isset($dto['overtimeMinutes']) && (! empty($dto['checkInAt']) || ! empty($dto['checkOutAt']))) {
            $c = $this->computeOvertimeAndEarnings($user->companyId, $employeeId, $day, $checkOutAt, $checkInAt, $dto['status'], $this->shiftFor($employeeId, $day));
            $extra['work_minutes'] = $c['workMinutes'];
            $extra['overtime_minutes'] = $c['overtimeMinutes'];
            if (! isset($dto['todaysEarnings'])) {
                $extra['todays_earnings'] = $c['todaysEarnings'];
            }
        }

        $note = array_key_exists('correctionNote', $dto) && $dto['correctionNote'] !== null ? ['correction_note' => $dto['correctionNote']] : [];
        if ($existing) {
            $existing->update(['status' => $dto['status'], 'corrected_by' => $user->id] + $note + $extra);
            $record = $existing->refresh();
        } else {
            $record = AttendanceRecord::create([
                'company_id' => $user->companyId, 'employee_id' => $employeeId, 'date' => $day, 'status' => $dto['status'],
                'check_in_at' => ! empty($dto['checkInAt']) ? Tz::parse($dto['checkInAt']) : null,
                'check_out_at' => ! empty($dto['checkOutAt']) ? Tz::parse($dto['checkOutAt']) : null,
                'method' => $dto['method'] ?? 'MANUAL', 'corrected_by' => $user->id,
            ] + $note + $extra)->refresh();
        }

        $this->writeAttendanceAudit($user->companyId, $record->id, $employeeId, $user->id, 'CORRECT', $beforeJson, $this->recordSnapshot($record), $dto['correctionNote'] ?? null);
        Audit::log($user->companyId, 'UPDATE', 'AttendanceRecord', $record->id, $user->id, ['correction' => true, 'status' => $dto['status']]);

        $this->reapplyLateConversionsForMonth($user->companyId, $employeeId, $day->year, $day->month);
        $refreshed = AttendanceRecord::find($record->id) ?? $record;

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

        $day = Tz::utc($rec->date);
        $shift = $this->shiftFor($rec->employee_id, $day);

        $provisional = self::jsRound(($logoutAt->getTimestamp() - $rec->check_in_at->getTimestamp()) / 60);
        $halfHours = $this->setting($rec->company_id, 'office.half_day_hours', 4);
        $fullHours = $this->setting($rec->company_id, 'office.full_day_hours', 8);
        $hours = $provisional / 60;
        if ($hours < $halfHours) {
            $status = 'A';
        } elseif ($hours < $fullHours) {
            $status = 'HD';
        } else {
            $status = $rec->is_late ? 'L' : 'P';
        }

        $c = $this->computeOvertimeAndEarnings($rec->company_id, $rec->employee_id, $day, $logoutAt, Tz::utc($rec->check_in_at), $status, $shift);

        AttendanceRecord::where('id', $rec->id)->first()->update([
            'work_minutes' => $c['workMinutes'], 'overtime_minutes' => $c['overtimeMinutes'], 'todays_earnings' => $c['todaysEarnings'],
            'status' => $status, 'check_out_source' => AttendancePrivacy::SYSTEM_LOGOUT, 'check_out_address' => $autoAddress,
            'check_out_maps_url' => $autoMaps, 'check_out_latitude' => $rec->check_in_latitude, 'check_out_longitude' => $rec->check_in_longitude,
        ]);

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
