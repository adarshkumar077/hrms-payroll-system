<?php

namespace App\Services\Attendance;

use App\Support\Settings;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Nightly retention (docs/ATTENDANCE-PAYROLL-RULES.md §8): selfies and GPS fields (coordinates,
 * address, maps link) older than `attendance.retention_months` (default 6) are deleted. The status,
 * times and hours are kept. Stored selfie objects (`storage:<key>`) are removed from object storage.
 * Idempotent: rows already cleared are not selected again.
 */
final class AttendanceMediaPurge
{
    private const RECORD_SELFIES = ['selfie_url', 'check_in_selfie_url', 'check_out_selfie_url'];

    private const RECORD_GEO = [
        'latitude', 'longitude', 'check_in_latitude', 'check_in_longitude', 'check_in_address', 'check_in_maps_url',
        'check_out_latitude', 'check_out_longitude', 'check_out_address', 'check_out_maps_url',
    ];

    private const PUNCH_FIELDS = ['latitude', 'longitude', 'accuracy_m', 'address', 'maps_url', 'selfie_url'];

    /** camelCase keys of the same fields inside audit-log before/after snapshots. */
    private const AUDIT_KEYS = [
        'selfieUrl', 'checkInSelfieUrl', 'checkOutSelfieUrl', 'latitude', 'longitude', 'checkInLatitude', 'checkInLongitude',
        'checkInAddress', 'checkInMapsUrl', 'checkOutLatitude', 'checkOutLongitude', 'checkOutAddress', 'checkOutMapsUrl',
    ];

    /** @return array{companies:array<int,array>, records:int, punches:int, files:int, auditLogs:int} */
    public function run(?DateTimeInterface $now = null): array
    {
        $now = $now ? CarbonImmutable::instance($now) : CarbonImmutable::now('UTC');
        $out = ['companies' => [], 'records' => 0, 'punches' => 0, 'files' => 0, 'auditLogs' => 0];

        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $months = max(1, (int) Settings::number($companyId, 'attendance.retention_months', 6));
            $cutoffKey = Tz::ist($now)->startOfDay()->subMonthsNoOverflow($months)->format('Y-m-d');
            $cutoffAt = CarbonImmutable::parse($cutoffKey, Tz::business())->utc();

            $r = $this->purgeRecords($companyId, $cutoffKey);
            $p = $this->purgePunches($companyId, $cutoffAt);
            $a = $this->scrubAuditLogs($companyId, $cutoffAt);

            $out['companies'][] = ['companyId' => $companyId, 'retentionMonths' => $months, 'cutoff' => $cutoffKey,
                'records' => $r['rows'], 'punches' => $p['rows'], 'files' => $r['files'] + $p['files'], 'auditLogs' => $a];
            $out['records'] += $r['rows'];
            $out['punches'] += $p['rows'];
            $out['files'] += $r['files'] + $p['files'];
            $out['auditLogs'] += $a;
        }

        return $out;
    }

    private function deleteSelfie(?string $value): int
    {
        if (! SelfieStorage::isStorageRef($value)) {
            return 0;
        }
        try {
            return ObjectStorage::delete(SelfieStorage::keyFromRef($value)) ? 1 : 0;
        } catch (\Throwable $e) {
            Log::warning("Selfie purge failed for {$value}: {$e->getMessage()}");

            return 0;
        }
    }

    /** @return array{rows:int, files:int} */
    private function purgeRecords(string $companyId, string $cutoffKey): array
    {
        $cols = array_merge(self::RECORD_SELFIES, self::RECORD_GEO);
        $rows = 0;
        $files = 0;
        DB::table('attendance_records')->where('company_id', $companyId)->where('date', '<', $cutoffKey)
            ->where(function ($q) use ($cols) {
                foreach ($cols as $c) {
                    $q->orWhereNotNull($c);
                }
            })
            ->select(array_merge(['id', 'source_note'], $cols))
            ->chunkById(200, function ($chunk) use (&$rows, &$files) {
                foreach ($chunk as $rec) {
                    foreach (self::RECORD_SELFIES as $c) {
                        $files += $this->deleteSelfie($rec->{$c});
                    }
                    $update = array_fill_keys(array_merge(self::RECORD_SELFIES, self::RECORD_GEO), null);
                    $update['source_note'] = $this->scrubSourceNote($rec->source_note);
                    DB::table('attendance_records')->where('id', $rec->id)->update($update);
                    $rows++;
                }
            });

        return ['rows' => $rows, 'files' => $files];
    }

    /** @return array{rows:int, files:int} */
    private function purgePunches(string $companyId, CarbonImmutable $cutoffAt): array
    {
        $rows = 0;
        $files = 0;
        DB::table('attendance_punches')->where('company_id', $companyId)->where('punched_at', '<', $cutoffAt->format('Y-m-d H:i:s.v'))
            ->where(function ($q) {
                foreach (self::PUNCH_FIELDS as $c) {
                    $q->orWhereNotNull($c);
                }
            })
            ->select(array_merge(['id'], self::PUNCH_FIELDS))
            ->chunkById(200, function ($chunk) use (&$rows, &$files) {
                foreach ($chunk as $p) {
                    $files += $this->deleteSelfie($p->selfie_url);
                    DB::table('attendance_punches')->where('id', $p->id)->update(array_fill_keys(self::PUNCH_FIELDS, null));
                    $rows++;
                }
            });

        return ['rows' => $rows, 'files' => $files];
    }

    /** source_note is JSON {address, deviceInfo, accuracyM, note}: drop the address, keep the rest. */
    private function scrubSourceNote(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }
        $j = json_decode($note, true);
        if (! is_array($j)) {
            return $note;
        }
        foreach (['address', 'accuracyM'] as $k) {
            if (array_key_exists($k, $j)) {
                $j[$k] = null;
            }
        }

        return (string) json_encode($j, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function scrubAuditLogs(string $companyId, CarbonImmutable $cutoffAt): int
    {
        $n = 0;
        DB::table('attendance_audit_logs')->where('company_id', $companyId)->where('created_at', '<', $cutoffAt->format('Y-m-d H:i:s.v'))
            ->where(fn ($q) => $q->whereNotNull('before_json')->orWhereNotNull('after_json'))
            ->select(['id', 'before_json', 'after_json'])
            ->chunkById(200, function ($chunk) use (&$n) {
                foreach ($chunk as $log) {
                    $update = [];
                    foreach (['before_json', 'after_json'] as $col) {
                        $scrubbed = $this->scrubSnapshot($log->{$col});
                        if ($scrubbed !== $log->{$col}) {
                            $update[$col] = $scrubbed;
                        }
                    }
                    if ($update) {
                        DB::table('attendance_audit_logs')->where('id', $log->id)->update($update);
                        $n++;
                    }
                }
            });

        return $n;
    }

    private function scrubSnapshot(?string $json): ?string
    {
        if ($json === null) {
            return null;
        }
        $j = json_decode($json, true);
        if (! is_array($j)) {
            return $json;
        }
        $changed = false;
        foreach (self::AUDIT_KEYS as $k) {
            if (isset($j[$k])) {
                $j[$k] = null;
                $changed = true;
            }
        }
        if (isset($j['sourceNote']) && is_string($j['sourceNote'])) {
            $note = $this->scrubSourceNote($j['sourceNote']);
            if ($note !== $j['sourceNote']) {
                $j['sourceNote'] = $note;
                $changed = true;
            }
        }

        return $changed ? (string) json_encode($j, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $json;
    }
}
