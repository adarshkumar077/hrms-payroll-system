<?php

namespace App\Services\Otp;

use App\Exceptions\ApiException;
use App\Services\Mail\MailService;
use App\Services\Mail\OtpEmailTemplate;
use App\Services\Sms\SmsService;
use App\Support\Audit;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Port of apps/api/src/auth/otp/otp.service.ts: mobile OTP login for employee accounts.
 *
 * - Delivery: SMS gateway when configured, otherwise email (SMTP); neither → disabled (503).
 * - Codes are 6 digits, stored only as HMAC-SHA256(key, "<challengeId>:<code>"); the key is
 *   OTP_HASH_SECRET (≥ 32 chars) or HMAC(JWT_ACCESS_SECRET, "eitf-otp-hash-key-v1").
 * - 30 s resend cooldown, 5/hour and 10/day per mobile, OTP_MAX_PER_IP_PER_HOUR per IP,
 *   5 wrong attempts per challenge, single use. Request/verify for one number are serialised
 *   with pg_advisory_xact_lock(hashtext('otp:<company>:<mobile>')) — the same key as Node.
 * - OTP_TTL_MINUTES clamped to 2–10 (default 5 minutes).
 */
class OtpService
{
    public const LENGTH = 6;

    public const TTL_SECONDS = 300;

    public const RESEND_COOLDOWN_SECONDS = 30;

    public const MAX_VERIFY_ATTEMPTS = 5;

    public const MAX_PER_MOBILE_PER_HOUR = 5;

    public const MAX_PER_MOBILE_PER_DAY = 10;

    public const RETENTION_DAYS = 7;

    public const SENT_MESSAGE = 'If this mobile number is registered for employee login, an OTP has been sent to the email address registered with HR.';

    public const SENT_SMS_MESSAGE = 'If this mobile number is registered for employee login, an OTP has been sent to it by SMS.';

    public const INVALID_MESSAGE = 'Invalid or expired OTP.';

    public const EXPIRED_MESSAGE = 'This OTP has expired. Please request a new OTP.';

    public const NONE_MESSAGE = 'No active OTP for this number. Please request a new OTP.';

    public const TOO_MANY_ATTEMPTS_MESSAGE = 'Too many incorrect attempts. Please request a new OTP.';

    public const UNAVAILABLE_MESSAGE = 'Mobile OTP login is not configured on this server: neither SMS nor email (SMTP) delivery is set up. '
        .'Please sign in with your password, or ask your administrator to configure SMS or email (see docs/EMAIL_OTP_SETUP.md).';

    private const PRIVILEGED_ROLES = ['SUPER_ADMIN', 'ADMIN', 'HR'];

    /** Employment statuses that end self-service access even if is_active was left true. */
    private const ENDED_EMPLOYMENT = ['INACTIVE', 'TERMINATED', 'RESIGNED'];

    public function __construct(
        private readonly MailService $mail,
        private readonly SmsService $sms,
    ) {}

    public static function incorrectMessage(int $remaining): string
    {
        return $remaining > 0
            ? "Incorrect OTP. {$remaining} attempt".($remaining === 1 ? '' : 's').' remaining.'
            : 'Incorrect OTP. Please request a new OTP.';
    }

    /**
     * isOtpEligible: employee self-service accounts only. A LOCKED account whose timed lockout
     * already expired is eligible when $lockoutMinutes is given (login then auto-unlocks it).
     *
     * @param  array{status: string, lockedAt?: ?\DateTimeInterface, employeeId: ?string, roles: string[], employee?: ?array{isActive: bool, status?: ?string}}|null  $user
     */
    public static function isEligible(?array $user, ?float $lockoutMinutes = null, ?\DateTimeInterface $now = null): bool
    {
        if (! $user) {
            return false;
        }
        $roles = array_values(array_filter($user['roles'] ?? []));
        if (! in_array('EMPLOYEE', $roles, true)) {
            return false;
        }
        if (array_intersect($roles, self::PRIVILEGED_ROLES)) {
            return false;
        }
        $emp = $user['employee'] ?? null;
        if (empty($user['employeeId']) || ! ($emp['isActive'] ?? false)) {
            return false;
        }
        if (! empty($emp['status']) && in_array($emp['status'], self::ENDED_EMPLOYMENT, true)) {
            return false;
        }
        if ($user['status'] === 'ACTIVE' || $user['status'] === 'PENDING_PASSWORD_CHANGE') {
            return true;
        }
        if ($user['status'] === 'LOCKED' && ! empty($user['lockedAt']) && $lockoutMinutes !== null) {
            $now ??= now()->toImmutable();

            return $now->getTimestamp() * 1000 + (int) $now->format('v')
                >= $user['lockedAt']->getTimestamp() * 1000 + (int) $user['lockedAt']->format('v') + $lockoutMinutes * 60_000;
        }

        return false;
    }

    /** 'sms' | 'email' | null */
    public function channel(): ?string
    {
        if ($this->sms->isConfigured()) {
            return 'sms';
        }
        if ($this->mail->isConfigured()) {
            return 'email';
        }

        return null;
    }

    public function isEnabled(): bool
    {
        return $this->channel() !== null && $this->hashKey() !== null;
    }

    /** OTP_TTL_MINUTES clamped to 2–10 minutes, default 5. */
    public function ttlSeconds(): int
    {
        $raw = config('auth.eitf.otp_ttl_minutes');
        $n = is_numeric($raw) ? (float) $raw : NAN;
        if (! is_finite($n) || $n <= 0) {
            return self::TTL_SECONDS;
        }

        return (int) round(min(10, max(2, $n)) * 60);
    }

    public function status(): array
    {
        $enabled = $this->isEnabled();

        return [
            'enabled' => $enabled,
            'channel' => $enabled ? $this->channel() : null,
            'codeLength' => self::LENGTH,
            'expiresInSeconds' => $this->ttlSeconds(),
            'resendAfterSeconds' => self::RESEND_COOLDOWN_SECONDS,
            ...($enabled ? [] : ['configurationError' => self::UNAVAILABLE_MESSAGE]),
        ];
    }

    // ── Hashing ────────────────────────────────────────────────────────────────

    private function hashKey(): ?string
    {
        $dedicated = trim((string) (config('auth.eitf.otp_hash_secret') ?? ''));
        if (strlen($dedicated) >= 32) {
            return $dedicated;
        }
        $jwt = trim((string) env('JWT_ACCESS_SECRET', ''));
        if (strlen($jwt) >= 32) {
            return hash_hmac('sha256', 'eitf-otp-hash-key-v1', $jwt, true);
        }

        return null;
    }

    /** The hash binds the code to its challenge id, so equal codes never produce equal hashes. */
    public function hashCode(string $challengeId, string $code): string
    {
        $key = $this->hashKey();
        if ($key === null) {
            throw new ApiException(503, self::UNAVAILABLE_MESSAGE);
        }

        return hash_hmac('sha256', "{$challengeId}:{$code}", $key);
    }

    private static function generateCode(): string
    {
        return str_pad((string) random_int(0, 10 ** self::LENGTH - 1), self::LENGTH, '0', STR_PAD_LEFT);
    }

    private function lockMobile(string $companyId, string $mobile): void
    {
        DB::select('SELECT 1 AS locked FROM (SELECT pg_advisory_xact_lock(hashtext(?))) AS l', ["otp:{$companyId}:{$mobile}"]);
    }

    private function assertEnabled(): void
    {
        if (! $this->isEnabled()) {
            throw new ApiException(503, self::UNAVAILABLE_MESSAGE);
        }
    }

    private static function ts(\DateTimeInterface $d): string
    {
        return CarbonImmutable::instance($d)->utc()->format('Y-m-d H:i:s.v');
    }

    private static function parse(?string $v): ?CarbonImmutable
    {
        return $v === null ? null : CarbonImmutable::parse($v, 'UTC');
    }

    // ── Account resolution ─────────────────────────────────────────────────────

    public function lockoutMinutes(string $companyId): float|int
    {
        $n = Settings::number($companyId, 'security.lockout_minutes', 30);

        return $n > 0 ? $n : 30;
    }

    public function findEligibleUserId(string $companyId, string $mobile): ?string
    {
        return $this->findEligibleRecipient($companyId, $mobile)['userId'] ?? null;
    }

    /** @return array{userId: string, mobile: string, email: string, name: ?string}|null */
    public function findEligibleRecipient(string $companyId, string $mobile): ?array
    {
        $accountId = $this->matchAccountId($companyId, $mobile);

        return $accountId ? $this->resolveRecipient($companyId, $accountId, $mobile) : null;
    }

    /** The single login account matching a mobile number (employee record's mobile is authoritative). */
    private function matchAccountId(string $companyId, string $mobile): ?string
    {
        $empIds = array_map(fn ($r) => $r->id, DB::select(
            "SELECT id FROM employees WHERE company_id = ? AND mobile IS NOT NULL
               AND right(regexp_replace(mobile, '[^0-9]', '', 'g'), 10) = ?",
            [$companyId, $mobile],
        ));
        $userRows = DB::select(
            "SELECT id, employee_id FROM users WHERE company_id = ? AND mobile IS NOT NULL
               AND right(regexp_replace(mobile, '[^0-9]', '', 'g'), 10) = ?",
            [$companyId, $mobile],
        );

        $byEmployee = $empIds
            ? DB::table('users')->where('company_id', $companyId)->whereIn('employee_id', $empIds)->pluck('id')->all()
            : [];

        $linkedIds = array_values(array_filter(array_map(fn ($u) => $u->employee_id, $userRows)));
        $employeeMobile = [];
        if ($linkedIds) {
            foreach (DB::table('employees')->where('company_id', $companyId)->whereIn('id', $linkedIds)->get(['id', 'mobile']) as $e) {
                $employeeMobile[$e->id] = Mobile::nationalDigits($e->mobile);
            }
        }
        $byUserMobile = [];
        foreach ($userRows as $u) {
            if (! $u->employee_id) {
                $byUserMobile[] = $u->id; // unlinked accounts still count towards ambiguity

                continue;
            }
            $own = $employeeMobile[$u->employee_id] ?? null;
            if ($own === null || $own === $mobile) {
                $byUserMobile[] = $u->id;
            }
        }

        $ids = array_values(array_unique([...$byEmployee, ...$byUserMobile]));
        if (count($ids) === 0) {
            return null;
        }
        if (count($ids) > 1) {
            Log::warning('OTP login refused: mobile '.Mobile::mask($mobile).' is linked to '.count($ids).' accounts. HR should fix the duplicate.');

            return null;
        }

        return $ids[0];
    }

    /**
     * Eligibility input for isEligible() from the DB (user + roles + linked employee).
     *
     * @return array<string, mixed>|null
     */
    public static function loadEligibilityUser(string $companyId, string $userId): ?array
    {
        $u = DB::table('users')->where('id', $userId)->where('company_id', $companyId)->first();
        if (! $u) {
            return null;
        }
        $roles = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $u->id)->pluck('roles.code')->map(fn ($c) => (string) $c)->all();
        $emp = $u->employee_id ? DB::table('employees')->where('id', $u->employee_id)->first() : null;

        return [
            'id' => $u->id,
            'status' => (string) $u->status,
            'lockedAt' => self::parse($u->locked_at),
            'employeeId' => $u->employee_id,
            'roles' => $roles,
            'employee' => $emp ? [
                'isActive' => (bool) $emp->is_active,
                'status' => $emp->status,
                'email' => $emp->email,
                'firstName' => $emp->first_name,
                'displayName' => $emp->display_name,
            ] : null,
        ];
    }

    private function resolveRecipient(string $companyId, string $userId, string $mobile): ?array
    {
        $user = self::loadEligibilityUser($companyId, $userId);
        $lockout = ($user['status'] ?? null) === 'LOCKED' ? $this->lockoutMinutes($companyId) : null;
        if (! $user || ! self::isEligible($user, $lockout)) {
            return null;
        }
        $email = strtolower(trim((string) ($user['employee']['email'] ?? '')));
        $name = ($user['employee']['displayName'] ?? null) ?: (($user['employee']['firstName'] ?? null) ?: null);
        if ($this->channel() === 'sms') {
            return ['userId' => $user['id'], 'mobile' => $mobile, 'email' => $email, 'name' => $name];
        }
        if (! MailService::isDeliverableEmail($email)) {
            Log::warning('OTP login refused: employee with mobile '.Mobile::mask($mobile).' has no valid registered email. HR should update it.');

            return null;
        }

        return ['userId' => $user['id'], 'mobile' => $mobile, 'email' => $email, 'name' => $name];
    }

    /** Daily purge of OTP rows older than 7 days (they hold mobile numbers and IPs). */
    public function purgeOldChallenges(): int
    {
        $cutoff = now()->toImmutable()->subDays(self::RETENTION_DAYS);
        $count = DB::table('otp_challenges')->where('created_at', '<', self::ts($cutoff))->delete();
        if ($count) {
            Log::info("Purged {$count} OTP challenge(s) older than ".self::RETENTION_DAYS.' days');
        }

        return $count;
    }

    // ── Request ────────────────────────────────────────────────────────────────

    public function request(string $companyId, mixed $rawMobile, ?string $ip = null): array
    {
        $this->assertEnabled();
        $mobile = Mobile::normalizeIndian($rawMobile);
        if (! $mobile) {
            throw new ApiException(400, 'Enter a valid 10-digit Indian mobile number.');
        }

        if ($ip) {
            $max = (int) config('auth.eitf.otp_max_per_ip_per_hour', 300);
            $max = $max > 0 ? $max : 300;
            $ipCount = DB::table('otp_challenges')->where('request_ip', $ip)
                ->where('created_at', '>=', self::ts(now()->toImmutable()->subHour()))->count();
            if ($ipCount >= $max) {
                throw new ApiException(429, 'Too many OTP requests from this network. Try again later.');
            }
        }

        // Resolved for every number, registered or not, so timing and responses stay uniform.
        $recipient = $this->findEligibleRecipient($companyId, $mobile);
        $userId = $recipient['userId'] ?? null;
        $id = (string) Str::uuid();
        $code = self::generateCode();
        $codeHash = $this->hashCode($id, $code);

        DB::transaction(function () use ($companyId, $mobile, $userId, $id, $codeHash, $ip) {
            $this->lockMobile($companyId, $mobile);
            $now = now()->toImmutable();
            $nowMs = $now->getTimestamp() * 1000 + (int) $now->format('v');

            $last = DB::table('otp_challenges')->where('company_id', $companyId)->where('mobile', $mobile)
                ->orderByDesc('created_at')->value('created_at');
            if ($last !== null) {
                $lastAt = self::parse($last);
                $waitMs = $lastAt->getTimestamp() * 1000 + (int) $lastAt->format('v') + self::RESEND_COOLDOWN_SECONDS * 1000 - $nowMs;
                if ($waitMs > 0) {
                    $secs = (int) ceil($waitMs / 1000);
                    throw new ApiException(429, "Please wait {$secs} seconds before requesting a new OTP.");
                }
            }

            $base = DB::table('otp_challenges')->where('company_id', $companyId)->where('mobile', $mobile);
            $hourCount = (clone $base)->where('created_at', '>=', self::ts($now->subHour()))->count();
            $dayCount = (clone $base)->where('created_at', '>=', self::ts($now->subDay()))->count();
            if ($hourCount >= self::MAX_PER_MOBILE_PER_HOUR || $dayCount >= self::MAX_PER_MOBILE_PER_DAY) {
                throw new ApiException(429, 'Too many OTP requests for this number. Try again later.');
            }

            // A new OTP supersedes any older unused one.
            DB::table('otp_challenges')->where('company_id', $companyId)->where('mobile', $mobile)
                ->whereNull('consumed_at')->update(['consumed_at' => self::ts($now)]);

            DB::table('otp_challenges')->insert([
                'id' => $id,
                'company_id' => $companyId,
                'user_id' => $userId,
                'mobile' => $mobile,
                'code_hash' => $codeHash,
                'purpose' => 'login',
                'attempts' => 0,
                'expires_at' => self::ts($now->addSeconds($this->ttlSeconds())),
                'created_at' => self::ts($now),
                'request_ip' => $ip,
                'sms_status' => $userId ? 'queued' : 'not_sent',
            ]);
        });

        // Delivered after the response is sent, so the response time does not reveal whether the
        // number is registered (Node: fire-and-forget promise).
        if ($recipient) {
            \Illuminate\Support\defer(function () use ($id, $recipient, $code, $mobile) {
                try {
                    $this->deliver($id, $recipient, $code);
                } catch (\Throwable $e) {
                    Log::error('OTP delivery bookkeeping failed for '.Mobile::mask($mobile).': '.$e->getMessage());
                }
            });
        }

        return [
            'message' => $this->channel() === 'sms' ? self::SENT_SMS_MESSAGE : self::SENT_MESSAGE,
            'channel' => $this->channel(),
            'expiresInSeconds' => $this->ttlSeconds(),
            'resendAfterSeconds' => self::RESEND_COOLDOWN_SECONDS,
        ];
    }

    /** Sends the OTP (SMS or email) and records the outcome (never the code). */
    public function deliver(string $challengeId, array $recipient, string $code): array
    {
        if ($this->channel() === 'sms') {
            $result = $this->sms->sendOtp($recipient['mobile'], $code);
        } else {
            $tpl = OtpEmailTemplate::build(
                $code,
                (int) round($this->ttlSeconds() / 60),
                $recipient['name'] ?? null,
                config('auth.eitf.support_contact'),
            );
            $result = $this->mail->send([
                'to' => $recipient['email'], 'subject' => $tpl['subject'], 'text' => $tpl['text'],
                'html' => $tpl['html'], 'category' => 'otp',
            ]);
            if (! $result['ok']) {
                Log::error('OTP email delivery failed for '.MailService::maskEmail($recipient['email']).': '.($result['error'] ?? ''));
            }
        }
        // Column sms_status records the delivery outcome for either channel.
        DB::table('otp_challenges')->where('id', $challengeId)->update([
            'sms_status' => $result['ok'] ? 'sent' : 'failed',
            'provider_message_id' => isset($result['messageId']) && $result['messageId'] !== null
                ? mb_substr((string) $result['messageId'], 0, 190) : null,
        ]);

        return $result;
    }

    // ── Verify ─────────────────────────────────────────────────────────────────

    /** Returns the user id on success. Every failure is a 401 with a specific message. */
    public function verify(string $companyId, mixed $rawMobile, mixed $rawCode, ?string $ip = null, ?string $ua = null): string
    {
        $this->assertEnabled();
        $mobile = Mobile::normalizeIndian($rawMobile);
        $code = is_string($rawCode) ? trim($rawCode) : '';
        if (! $mobile || ! preg_match('/^\d{'.self::LENGTH.'}$/', $code)) {
            throw new ApiException(401, self::INVALID_MESSAGE);
        }

        $outcome = DB::transaction(function () use ($companyId, $mobile, $code) {
            $this->lockMobile($companyId, $mobile);
            $now = now()->toImmutable();
            $ch = DB::table('otp_challenges')->where('company_id', $companyId)->where('mobile', $mobile)
                ->whereNull('consumed_at')->orderByDesc('created_at')->first();
            if (! $ch) {
                return ['ok' => false, 'reason' => 'none'];
            }
            $consume = fn (array $extra = []) => DB::table('otp_challenges')->where('id', $ch->id)
                ->update(['consumed_at' => self::ts($now), ...$extra]);
            if (self::parse($ch->expires_at)->lessThanOrEqualTo($now)) {
                $consume();

                return ['ok' => false, 'reason' => 'expired', 'userId' => $ch->user_id];
            }
            if ($ch->attempts >= self::MAX_VERIFY_ATTEMPTS) {
                $consume();

                return ['ok' => false, 'reason' => 'too_many', 'userId' => $ch->user_id];
            }

            $attempts = $ch->attempts + 1;
            $matches = hash_equals($ch->code_hash, $this->hashCode($ch->id, $code));
            if (! $matches) {
                $exhausted = $attempts >= self::MAX_VERIFY_ATTEMPTS;
                DB::table('otp_challenges')->where('id', $ch->id)->update([
                    'attempts' => $attempts,
                    'consumed_at' => $exhausted ? self::ts($now) : null,
                ]);

                return [
                    'ok' => false,
                    'reason' => $exhausted ? 'too_many' : 'mismatch',
                    'userId' => $ch->user_id,
                    'remaining' => self::MAX_VERIFY_ATTEMPTS - $attempts,
                ];
            }

            // Single use: consumed inside the same locked transaction that checked it.
            $consume(['attempts' => $attempts]);
            if (! $ch->user_id) {
                return ['ok' => false, 'reason' => 'mismatch', 'remaining' => 0];
            }

            return ['ok' => true, 'userId' => $ch->user_id];
        });

        if ($outcome['ok']) {
            return $outcome['userId'];
        }

        if (! empty($outcome['userId'])) {
            try {
                Audit::log($companyId, 'LOGIN_FAILED', 'User', $outcome['userId'], $outcome['userId'],
                    ['method' => 'mobile_otp', 'reason' => $outcome['reason']], $ip, $ua);
            } catch (\Throwable) {
                // audit failures never change the response
            }
        }
        $message = match ($outcome['reason']) {
            'too_many' => self::TOO_MANY_ATTEMPTS_MESSAGE,
            'expired' => self::EXPIRED_MESSAGE,
            'none' => self::NONE_MESSAGE,
            default => self::incorrectMessage($outcome['remaining'] ?? 0),
        };
        throw new ApiException(401, $message);
    }
}
