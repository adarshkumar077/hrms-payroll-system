<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * audit_logs writer, mirroring apps/api/src/audit/audit.service.ts + common/sanitize-log.util.ts.
 * `action` must be a value of the Postgres enum AuditAction (see database/schema.sql).
 */
final class Audit
{
    private const SENSITIVE_KEYS = [
        'password', 'passwordhash', 'currentpassword', 'newpassword', 'confirmpassword', 'refreshtoken',
        'accesstoken', 'token', 'secret', 'totpcode', 'otp', 'code', 'salary', 'ctc', 'bankaccount',
        'aadhaar', 'pan', 'authorization',
    ];

    public static function log(
        string $companyId,
        string $action,
        string $entityType,
        ?string $entityId = null,
        ?string $actorId = null,
        ?array $metadata = null,
        ?string $ip = null,
        ?string $userAgent = null,
    ): void {
        DB::table('audit_logs')->insert([
            'id' => Cuid::generate(),
            'company_id' => $companyId,
            'actor_id' => $actorId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'metadata' => $metadata === null ? null : json_encode(self::sanitize($metadata)),
            'ip_address' => $ip,
            'user_agent' => $userAgent,
            'created_at' => now('UTC'),
        ]);
    }

    public static function sanitize(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 6) {
            return '[truncated]';
        }
        if (is_string($value)) {
            return preg_match('/eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+|\$2[aby]?\$\d+\$[.\/A-Za-z0-9]{53}/', $value)
                ? '[REDACTED]' : $value;
        }
        if (! is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $k => $v) {
            $sensitive = is_string($k) && (in_array(strtolower($k), self::SENSITIVE_KEYS, true)
                || preg_match('/password|token|secret|salary|aadhaar|pan/i', $k));
            $out[$k] = $sensitive
                ? '[REDACTED]' : self::sanitize($v, $depth + 1);
        }

        return $out;
    }
}
