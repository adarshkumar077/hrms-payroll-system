<?php

namespace App\Services\Holidays;

use App\Exceptions\ApiException;
use App\Models\Employee;
use App\Models\Holiday;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Port of apps/api/src/holidays/holidays.service.ts. */
final class HolidayService
{
    public const LAST_SATURDAY_OVERRIDE_TAG = 'LAST_SATURDAY_OVERRIDE';

    public const WORKING_DAY_TAG = 'WORKING_DAY';

    /** `new Date(str)` for the ISO strings the DTOs accept (date-only strings are UTC midnight). */
    public static function parseDate(string $s): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::parse($s, 'UTC')->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    public static function toDateKey(\DateTimeInterface|string $d): string
    {
        if (is_string($d)) {
            return substr($d, 0, 10);
        }

        return CarbonImmutable::instance($d)->utc()->format('Y-m-d');
    }

    /** @return array{type:string,dayStatus:string,systemTag:?string,defaultName:string} */
    public static function mapQuickActionStatus(string $status): array
    {
        return match ($status) {
            'PH', 'PAID_HOLIDAY' => ['type' => 'NATIONAL', 'dayStatus' => 'PH', 'systemTag' => null, 'defaultName' => 'Paid Holiday'],
            'WO', 'WEEKLY_OFF' => ['type' => 'COMPANY', 'dayStatus' => 'WO', 'systemTag' => null, 'defaultName' => 'Weekly Off'],
            'FESTIVAL', 'FESTIVAL_HOLIDAY' => ['type' => 'FESTIVAL', 'dayStatus' => 'PH', 'systemTag' => null, 'defaultName' => 'Festival Holiday'],
            'OFFICE', 'OFFICE_HOLIDAY' => ['type' => 'OFFICE', 'dayStatus' => 'PH', 'systemTag' => null, 'defaultName' => 'Office Holiday'],
            'HD', 'HALF_DAY' => ['type' => 'COMPANY', 'dayStatus' => 'HD', 'systemTag' => null, 'defaultName' => 'Half Day'],
            'WORK', 'WORKING_DAY' => ['type' => 'COMPANY', 'dayStatus' => 'WORK', 'systemTag' => self::WORKING_DAY_TAG, 'defaultName' => 'Working Day'],
            default => ['type' => 'COMPANY', 'dayStatus' => 'PH', 'systemTag' => null, 'defaultName' => 'Holiday'],
        };
    }

    /**
     * @param  array{year?:?int,month?:?int,status?:?string,paid?:?string,q?:?string}  $opts
     * @return array<int,array<string,mixed>>
     */
    public function list(string $companyId, array $opts = []): array
    {
        $y = $opts['year'] ?? (int) now(config('app.business_timezone', 'Asia/Kolkata'))->format('Y');
        $from = sprintf('%04d-01-01', $y);
        $to = sprintf('%04d-12-31', $y);

        $rows = Holiday::where('company_id', $companyId)
            ->where(fn ($q) => $q->whereBetween('date', [$from, $to])->orWhere('repeat_yearly', true))
            ->orderBy('date')->get();

        $actorIds = $rows->pluck('created_by_id')->filter()->unique()->values()->all();
        $actors = $actorIds
            ? DB::table('users')->whereIn('id', $actorIds)->get(['id', 'display_name', 'email'])->keyBy('id')
            : collect();

        $mapped = [];
        foreach ($rows as $h) {
            $actor = $h->created_by_id ? $actors->get($h->created_by_id) : null;
            $row = $h->toApi();
            $row['date'] = self::toDateKey($h->date);
            $row['payment'] = $h->is_paid ? 'Paid' : 'Unpaid';
            $row['statusLabel'] = $this->statusLabel($h->day_status, $h->type, $h->system_tag);
            $name = $actor ? ($actor->display_name ?: $actor->email) : null;
            $row['createdByName'] = $name ?: '—';
            $row['createdById'] = $h->created_by_id;
            $mapped[] = $row;
        }

        if (! empty($opts['month'])) {
            $month = (int) $opts['month'];
            $mapped = array_values(array_filter($mapped, function ($h) use ($month, $y) {
                $key = $h['date'];

                return (int) substr($key, 5, 2) === $month && (str_starts_with($key, "$y-") || $h['repeatYearly']);
            }));
        }
        if (! empty($opts['status'])) {
            $s = strtoupper($opts['status']);
            $mapped = array_values(array_filter($mapped, function ($h) use ($s) {
                $label = strtoupper((string) $h['statusLabel']);
                $ds = strtoupper((string) ($h['dayStatus'] ?? ''));

                return str_contains($label, $s) || $ds === $s || $h['type'] === $s;
            }));
        }
        if (in_array($opts['paid'] ?? null, ['Paid', 'paid'], true)) {
            $mapped = array_values(array_filter($mapped, fn ($h) => $h['isPaid']));
        } elseif (in_array($opts['paid'] ?? null, ['Unpaid', 'unpaid'], true)) {
            $mapped = array_values(array_filter($mapped, fn ($h) => ! $h['isPaid']));
        }
        if (isset($opts['q']) && trim($opts['q']) !== '') {
            $q = mb_strtolower(trim($opts['q']));
            $mapped = array_values(array_filter($mapped, fn ($h) => str_contains(mb_strtolower($h['name']), $q)));
        }

        return $mapped;
    }

    private function statusLabel(?string $dayStatus, string $type, ?string $systemTag): string
    {
        if ($systemTag === self::WORKING_DAY_TAG || $dayStatus === 'WORK') {
            return 'Working Day';
        }
        if ($dayStatus === 'WO') {
            return 'Weekly Off (WO)';
        }
        if ($dayStatus === 'HD') {
            return 'Half Day (HD)';
        }
        if ($type === 'FESTIVAL') {
            return 'Festival Holiday';
        }
        if ($type === 'OFFICE') {
            return 'Office Holiday';
        }
        if ($dayStatus === 'PH' || $type === 'NATIONAL') {
            return 'Paid Holiday (PH)';
        }

        return $dayStatus ?: $type;
    }

    private function clearOtherLastSaturdayOverrides(string $companyId, int $year, int $month, ?string $exceptId = null): void
    {
        $from = sprintf('%04d-%02d-01', $year, $month);
        $to = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'UTC')->endOfMonth()->format('Y-m-d');
        $q = DB::table('holidays')->where('company_id', $companyId)
            ->where('system_tag', self::LAST_SATURDAY_OVERRIDE_TAG)
            ->whereBetween('date', [$from, $to]);
        if ($exceptId) {
            $q->where('id', '!=', $exceptId);
        }
        $q->update(['system_tag' => null, 'updated_at' => now('UTC')]);
    }

    private function writeAudit(string $companyId, string $actorId, string $action, string $entityId, mixed $oldValue = null, mixed $newValue = null): void
    {
        $actor = DB::table('users')->where('id', $actorId)->first(['display_name', 'email']);
        $roles = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $actorId)->pluck('roles.code')->implode(',');
        Audit::log($companyId, $action, 'Holiday', $entityId, $actorId, [
            'userName' => ($actor->display_name ?? null) ?: ($actor->email ?? null) ?: $actorId,
            'role' => $roles,
            'oldValue' => $oldValue,
            'newValue' => $newValue,
            'at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.v\Z'),
        ]);
    }

    /** @param array<string,mixed> $dto */
    public function create(string $companyId, string $actorId, array $dto): Holiday
    {
        $date = self::parseDate($dto['date']);
        if (! $date) {
            throw new ApiException(400, 'Invalid holiday date');
        }

        $systemTag = null;
        if (! empty($dto['lastSaturdayOverride'])) {
            $systemTag = self::LAST_SATURDAY_OVERRIDE_TAG;
            $this->clearOtherLastSaturdayOverrides($companyId, (int) $date->format('Y'), (int) $date->format('n'));
        }

        $attrs = [
            'company_id' => $companyId,
            'name' => $dto['name'],
            'date' => $date,
            'is_optional' => $dto['isOptional'] ?? false,
            'is_paid' => $dto['isPaid'] ?? true,
            'system_tag' => $systemTag,
            'day_status' => $dto['dayStatus'] ?? 'PH',
            'repeat_yearly' => $dto['repeatYearly'] ?? false,
            'created_by_id' => $actorId,
            'departments' => $dto['departments'] ?? [],
            'employee_ids' => $dto['employeeIds'] ?? [],
            'notes' => $dto['notes'] ?? null,
        ];
        if (isset($dto['type'])) {
            $attrs['type'] = $dto['type'];
        }
        if (isset($dto['scope'])) {
            $attrs['scope'] = $dto['scope'];
        }
        $holiday = Holiday::create($attrs)->refresh();
        $this->writeAudit($companyId, $actorId, 'CREATE', $holiday->id, null, $holiday->toApi());

        return $holiday;
    }

    /** @param array<string,mixed> $dto */
    public function update(string $companyId, string $actorId, string $id, array $dto): Holiday
    {
        $existing = Holiday::where('id', $id)->where('company_id', $companyId)->first();
        if (! $existing) {
            throw new ApiException(404, 'Holiday not found');
        }
        $oldValue = $existing->toApi();

        $nextDate = isset($dto['date']) ? self::parseDate($dto['date']) : CarbonImmutable::instance($existing->date);
        $systemTag = $existing->system_tag;
        if (($dto['lastSaturdayOverride'] ?? null) === true) {
            $systemTag = self::LAST_SATURDAY_OVERRIDE_TAG;
            $this->clearOtherLastSaturdayOverrides($companyId, (int) $nextDate->format('Y'), (int) $nextDate->format('n'), $id);
        } elseif (($dto['lastSaturdayOverride'] ?? null) === false && $systemTag === self::LAST_SATURDAY_OVERRIDE_TAG) {
            $systemTag = null;
        }

        $map = [
            'name' => 'name', 'type' => 'type', 'scope' => 'scope', 'isOptional' => 'is_optional', 'isPaid' => 'is_paid',
            'dayStatus' => 'day_status', 'repeatYearly' => 'repeat_yearly', 'departments' => 'departments',
            'employeeIds' => 'employee_ids', 'notes' => 'notes',
        ];
        foreach ($map as $k => $col) {
            if (array_key_exists($k, $dto) && $dto[$k] !== null) {
                $existing->{$col} = $dto[$k];
            }
        }
        if (! empty($dto['date'])) {
            $existing->date = $nextDate;
        }
        $existing->system_tag = $systemTag;
        $existing->save();
        $holiday = $existing->refresh();
        $this->writeAudit($companyId, $actorId, 'UPDATE', $id, $oldValue, $holiday->toApi());

        return $holiday;
    }

    /** @return array{message:string} */
    public function remove(string $companyId, string $actorId, string $id): array
    {
        $existing = Holiday::where('id', $id)->where('company_id', $companyId)->first();
        if (! $existing) {
            throw new ApiException(404, 'Holiday not found');
        }
        $old = $existing->toApi();
        $existing->delete();
        $this->writeAudit($companyId, $actorId, 'DELETE', $id, $old, null);

        return ['message' => 'Holiday deleted'];
    }

    /**
     * Upsert from the Attendance Sheet Quick Action Bar.
     *
     * @param  array<string,mixed>  $dto
     * @return array<string,mixed>
     */
    public function quickUpsert(string $companyId, string $actorId, array $dto): array
    {
        $title = trim((string) ($dto['title'] ?? ''));
        if ($title === '') {
            throw new ApiException(400, 'Title is required');
        }
        $date = self::parseDate($dto['date']);
        if (! $date) {
            throw new ApiException(400, 'Invalid date');
        }

        $mapped = self::mapQuickActionStatus($dto['status']);
        $defaultPaid = $mapped['dayStatus'] === 'WO' || $mapped['dayStatus'] === 'PH'
            || in_array($mapped['type'], ['FESTIVAL', 'OFFICE', 'NATIONAL'], true);
        $isPaid = ! empty($dto['payment']) ? (bool) preg_match('/^paid$/i', $dto['payment']) : $defaultPaid;
        $repeatYearly = (bool) preg_match('/^yearly$/i', $dto['repeat'] ?? 'ONE_TIME');

        $systemTag = $mapped['systemTag'];
        if ($mapped['dayStatus'] === 'WO') {
            $lastDay = $date->setDate((int) $date->format('Y'), (int) $date->format('n') + 1, 0);
            $dow = (int) $lastDay->format('w');
            $daysBack = ($dow - 6 + 7) % 7;
            $lastSat = $lastDay->subDays($daysBack);
            if (self::toDateKey($lastSat) === self::toDateKey($date)) {
                $systemTag = self::LAST_SATURDAY_OVERRIDE_TAG;
                $this->clearOtherLastSaturdayOverrides($companyId, (int) $date->format('Y'), (int) $date->format('n'), $dto['id'] ?? null);
            }
        }

        $existing = ! empty($dto['id'])
            ? Holiday::where('id', $dto['id'])->where('company_id', $companyId)->first()
            : Holiday::where('company_id', $companyId)->where('date', $date->format('Y-m-d'))->orderByDesc('created_at')->first();

        if ($existing) {
            $old = $existing->toApi();
            $existing->name = $title;
            $existing->date = $date;
            $existing->type = $mapped['type'];
            $existing->is_paid = $isPaid;
            $existing->day_status = $mapped['dayStatus'];
            $existing->system_tag = $systemTag;
            $existing->repeat_yearly = $repeatYearly;
            $existing->save();
            $holiday = $existing->refresh();
            $this->writeAudit($companyId, $actorId, 'UPDATE', $holiday->id, $old, $holiday->toApi());

            return ['holiday' => $holiday, 'created' => false, 'message' => 'Attendance entry saved successfully.'];
        }

        $holiday = Holiday::create([
            'company_id' => $companyId, 'name' => $title, 'date' => $date, 'type' => $mapped['type'], 'scope' => 'ALL',
            'is_paid' => $isPaid, 'day_status' => $mapped['dayStatus'], 'system_tag' => $systemTag,
            'repeat_yearly' => $repeatYearly, 'created_by_id' => $actorId,
        ])->refresh();
        $this->writeAudit($companyId, $actorId, 'CREATE', $holiday->id, null, $holiday->toApi());

        return ['holiday' => $holiday, 'created' => true, 'message' => 'Attendance entry saved successfully.'];
    }

    /** @param array<string,mixed> $dto @return array<string,mixed> */
    public function importRows(string $companyId, string $actorId, array $dto): array
    {
        if (empty($dto['rows'])) {
            throw new ApiException(400, 'No rows to import');
        }
        $results = [];
        foreach ($dto['rows'] as $row) {
            try {
                DB::transaction(fn () => $this->quickUpsert($companyId, $actorId, [
                    'date' => $row['date'], 'title' => $row['title'], 'status' => $row['status'],
                    'payment' => $row['payment'], 'repeat' => $row['repeat'] ?? null,
                ]));
                $results[] = ['date' => $row['date'], 'title' => $row['title'], 'ok' => true];
            } catch (\Throwable $e) {
                $results[] = [
                    'date' => $row['date'], 'title' => $row['title'], 'ok' => false,
                    'error' => $e instanceof ApiException ? $e->getMessage() : 'Failed',
                ];
            }
        }

        return [
            'message' => 'Attendance entry saved successfully.',
            'imported' => count(array_filter($results, fn ($r) => $r['ok'])),
            'failed' => count(array_filter($results, fn ($r) => ! $r['ok'])),
            'results' => $results,
        ];
    }

    /** @return array<int,array<string,mixed>> */
    public function auditTrail(\App\Support\AuthUser $user, int $limit = 100): array
    {
        if (! $user->hasRole('SUPER_ADMIN')) {
            throw new ApiException(403, 'Only Super Admin can view the full holiday audit log');
        }
        $logs = DB::table('audit_logs')->where('company_id', $user->companyId)->where('entity_type', 'Holiday')
            ->orderByDesc('created_at')->limit(max(0, min($limit, 500)))->get();

        return $logs->map(function ($l) {
            $meta = $l->metadata ? json_decode($l->metadata, true) : [];
            $created = CarbonImmutable::parse($l->created_at, 'UTC');

            return [
                'id' => $l->id,
                'action' => $l->action,
                'entityId' => $l->entity_id,
                'userName' => $meta['userName'] ?? $l->actor_id,
                'role' => $meta['role'] ?? '',
                'date' => $created->format('Y-m-d'),
                'time' => $created->format('H:i:s'),
                'oldValue' => $meta['oldValue'] ?? null,
                'newValue' => $meta['newValue'] ?? null,
                'createdAt' => $created->format('Y-m-d\TH:i:s.v\Z'),
            ];
        })->all();
    }

    /** @return array<string,mixed> */
    public function calendarForEmployee(string $companyId, string $employeeId, ?int $year = null): array
    {
        $emp = Employee::where('id', $employeeId)->where('company_id', $companyId)->first();
        if (! $emp) {
            throw new ApiException(404, 'Employee not found');
        }
        $holidays = $this->list($companyId, ['year' => $year]);
        $applicable = array_values(array_filter($holidays, function ($h) use ($emp, $employeeId) {
            if ($h['scope'] === 'ALL') {
                return true;
            }
            if ($h['scope'] === 'DEPARTMENT') {
                return ! empty($emp->department) && in_array($emp->department, $h['departments'] ?? [], true);
            }

            return in_array($employeeId, $h['employeeIds'] ?? [], true);
        }));

        return [
            'holidays' => $applicable,
            'weeklyOffDays' => [0],
            'paidSaturday' => true,
            'sundayPaidWeeklyOff' => true,
            'lastSaturdayPaidWeeklyOff' => true,
        ];
    }
}
