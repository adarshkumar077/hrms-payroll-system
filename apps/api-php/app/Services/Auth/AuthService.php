<?php

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use App\Services\Otp\OtpService;
use App\Support\Audit;
use App\Support\AuthUser;
use App\Support\Cuid;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Port of apps/api/src/auth/auth.service.ts. Same tables, same refresh-token storage
 * (sha256 hex of the opaque token in refresh_tokens.token_hash), same messages and status codes.
 *
 * Users are handled as plain arrays: the `users` row (snake_case) plus `roles` (codes),
 * `roleNames` and `moduleAccess` (keys with can_access = true).
 */
class AuthService
{
    public const INVALID_LOGIN = 'Invalid User ID/Email or Password.';

    public function __construct(private readonly OtpService $otp) {}

    public static function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    private static function ts(?\DateTimeInterface $d = null): string
    {
        return CarbonImmutable::instance($d ?? now())->utc()->format('Y-m-d H:i:s.v');
    }

    private static function nowMs(): int
    {
        $n = now();

        return $n->getTimestamp() * 1000 + (int) $n->format('v');
    }

    private static function iso(?string $dbTs): ?string
    {
        return $dbTs === null ? null : CarbonImmutable::parse($dbTs, 'UTC')->format('Y-m-d\TH:i:s.v\Z');
    }

    public function resolveCompanyId(?string $companyId): string
    {
        if ($companyId) {
            $id = DB::table('companies')->where('id', $companyId)->where('is_active', true)->value('id');
            if (! $id) {
                throw new ApiException(400, 'Invalid company');
            }

            return $id;
        }
        $first = DB::table('companies')->where('is_active', true)->value('id');
        if (! $first) {
            throw new ApiException(400, 'No active company configured');
        }

        return $first;
    }

    /** users row + roles + module access as an array, or null. */
    public static function loadUser(callable $where): ?array
    {
        $q = DB::table('users');
        $where($q);
        $row = $q->first();
        if (! $row) {
            return null;
        }
        $u = (array) $row;
        $roles = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $u['id'])->orderBy('user_roles.created_at')
            ->get(['roles.code', 'roles.name']);
        $u['roles'] = $roles->pluck('code')->map(fn ($c) => (string) $c)->all();
        $u['roleNames'] = $roles->pluck('name')->all();
        $u['moduleAccess'] = DB::table('user_module_access')->where('user_id', $u['id'])
            ->where('can_access', true)->orderBy('created_at')->pluck('module_key')->all();

        return $u;
    }

    // ── OTP ────────────────────────────────────────────────────────────────────

    public function otpStatus(): array
    {
        return $this->otp->status();
    }

    public function requestOtp(array $dto, ?string $ip): array
    {
        $companyId = $this->resolveCompanyId($dto['companyId'] ?? null);

        return $this->otp->request($companyId, $dto['mobile'] ?? null, $ip);
    }

    public function verifyOtp(array $dto, array $meta): array
    {
        $companyId = $this->resolveCompanyId($dto['companyId'] ?? null);
        $userId = $this->otp->verify($companyId, $dto['mobile'] ?? null, $dto['code'] ?? null, $meta['ip'] ?? null, $meta['ua'] ?? null);

        // Re-check eligibility at login time: the account or employee may have changed since.
        $elig = OtpService::loadEligibilityUser($companyId, $userId);
        $lockout = ($elig['status'] ?? null) === 'LOCKED' ? $this->otp->lockoutMinutes($companyId) : null;
        if (! $elig || ! OtpService::isEligible($elig, $lockout)) {
            throw new ApiException(401, OtpService::INVALID_MESSAGE);
        }
        $user = self::loadUser(fn ($q) => $q->where('id', $userId)->where('company_id', $companyId));

        $this->ensureNotLocked($user); // auto-unlocks an expired timed lockout, as password login does
        $this->verifyTotpIfNeeded($user, $dto['totpCode'] ?? null);

        return $this->issueSession($user, $meta, false, 'mobile_otp');
    }

    // ── Password login ─────────────────────────────────────────────────────────

    private function nextLoginId(string $companyId, string $role): string
    {
        $ids = DB::table('users')->where('company_id', $companyId)->where('login_id', 'like', $role.'%')
            ->orderByDesc('login_id')->pluck('login_id');
        $next = 1;
        foreach ($ids as $id) {
            if (preg_match('/^'.$role.'(\d+)$/i', (string) $id, $m)) {
                $next = max($next, (int) $m[1] + 1);
            }
        }

        return $role.str_pad((string) $next, 3, '0', STR_PAD_LEFT);
    }

    public function loginPassword(array $dto, array $meta): array
    {
        $identifier = trim((string) ($dto['identifier'] ?? '')) ?: trim((string) ($dto['email'] ?? ''));
        if ($identifier === '') {
            throw new ApiException(400, 'Provide a User ID or email address');
        }
        $companyId = $this->resolveCompanyId($dto['companyId'] ?? null);
        $user = $this->findUserForLogin($companyId, $identifier);

        if (! $user || ! $user['password_hash']) {
            throw new ApiException(401, self::INVALID_LOGIN);
        }

        // Any linked employee profile must be active to sign in (not only EMPLOYEE role).
        if ($user['employee_id']) {
            $active = DB::table('employees')->where('company_id', $companyId)->where('id', $user['employee_id'])
                ->where('is_active', true)->exists();
            if (! $active) {
                throw new ApiException(401, 'Employee profile is inactive. Contact HR or Super Admin.');
            }
        }

        try {
            $this->ensureNotLocked($user);
        } catch (ApiException $e) {
            if ($e->getStatusCode() === 403) {
                throw $e;
            }
            throw new ApiException(401, self::INVALID_LOGIN);
        }

        // Node bcrypt hashes are $2b$; PHP's password_verify accepts $2a$/$2b$/$2y$.
        if (! password_verify((string) $dto['password'], $user['password_hash'])) {
            $this->registerFailedLogin($user);
            Audit::log($companyId, 'LOGIN_FAILED', 'User', $user['id'], $user['id'], null, $meta['ip'] ?? null, $meta['ua'] ?? null);
            throw new ApiException(401, self::INVALID_LOGIN);
        }

        $this->verifyTotpIfNeeded($user, $dto['totpCode'] ?? null);
        DB::table('users')->where('id', $user['id'])->update([
            'failed_login_attempts' => 0, 'locked_at' => null, 'updated_at' => self::ts(),
        ]);
        $user['failed_login_attempts'] = 0;
        $user['locked_at'] = null;

        return $this->issueSession($user, $meta);
    }

    private function findUserForLogin(string $companyId, string $identifier): ?array
    {
        $value = trim($identifier);
        if ($value === '') {
            return null;
        }
        $lower = mb_strtolower($value);

        $byLoginId = self::loadUser(fn ($q) => $q->where('company_id', $companyId)->whereRaw('lower(login_id) = ?', [$lower]));
        if ($byLoginId) {
            return $byLoginId;
        }
        $byEmail = self::loadUser(fn ($q) => $q->where('company_id', $companyId)->whereRaw('lower(email) = ?', [$lower]));
        if ($byEmail) {
            return $byEmail;
        }

        // Resolve via employee profile (code / work email / personal email)
        $employeeId = DB::table('employees')->where('company_id', $companyId)->where(function ($q) use ($lower) {
            $q->whereRaw('lower(employee_code) = ?', [$lower])
                ->orWhereRaw('lower(email) = ?', [$lower])
                ->orWhereRaw('lower(work_email) = ?', [$lower])
                ->orWhereRaw('lower(personal_email) = ?', [$lower]);
        })->value('id');
        if ($employeeId) {
            $byEmployee = self::loadUser(fn ($q) => $q->where('company_id', $companyId)->where('employee_id', $employeeId));
            if ($byEmployee) {
                return $byEmployee;
            }
        }

        $digits = preg_replace('/\D/', '', $value);
        if (strlen($digits) >= 10) {
            $mobileMatch = function ($q) use ($value, $digits) {
                $q->where('mobile', $value)->orWhere('mobile', $digits)
                    ->orWhere('mobile', 'like', '%'.substr($digits, -10));
            };
            $byMobile = self::loadUser(fn ($q) => $q->where('company_id', $companyId)->where($mobileMatch));
            if ($byMobile) {
                return $byMobile;
            }
            $empByMobile = DB::table('employees')->where('company_id', $companyId)->where($mobileMatch)->value('id');
            if ($empByMobile) {
                return self::loadUser(fn ($q) => $q->where('company_id', $companyId)->where('employee_id', $empByMobile));
            }
        }

        return null;
    }

    private function ensureNotLocked(array &$user): void
    {
        if ($user['status'] === 'INACTIVE') {
            throw new ApiException(403, 'This account is inactive. Contact HR or Super Admin for help.');
        }
        $isLocked = $user['status'] === 'LOCKED' || ! empty($user['locked_at']);
        if (! $isLocked) {
            return;
        }
        $lockMinutes = Settings::number($user['company_id'], 'security.lockout_minutes', 30);

        if (! empty($user['locked_at'])) {
            $lockedAt = CarbonImmutable::parse($user['locked_at'], 'UTC');
            $unlockAt = $lockedAt->getTimestamp() * 1000 + (int) $lockedAt->format('v') + $lockMinutes * 60_000;
            $now = self::nowMs();
            if ($now < $unlockAt) {
                $minsLeft = max(1, (int) ceil(($unlockAt - $now) / 60_000));
                throw new ApiException(403, "Account locked after too many failed attempts. Try again in about {$minsLeft} minute(s), or ask HR to unlock.");
            }
            DB::table('users')->where('id', $user['id'])->update([
                'locked_at' => null, 'failed_login_attempts' => 0, 'status' => 'ACTIVE', 'updated_at' => self::ts(),
            ]);
            $user['locked_at'] = null;
            $user['failed_login_attempts'] = 0;
            $user['status'] = 'ACTIVE';

            return;
        }

        throw new ApiException(403, 'Account is locked. Contact HR or Super Admin to unlock.');
    }

    private function registerFailedLogin(array &$user): void
    {
        $max = Settings::number($user['company_id'], 'security.max_failed_logins', 5);
        $attempts = (int) $user['failed_login_attempts'] + 1;
        $data = ['failed_login_attempts' => $attempts, 'updated_at' => self::ts()];
        if ($attempts >= $max) {
            $data['locked_at'] = self::ts();
            $data['status'] = 'LOCKED';
        }
        DB::table('users')->where('id', $user['id'])->update($data);
        $user = array_merge($user, $data);
    }

    private function verifyTotpIfNeeded(array &$user, mixed $totpCode): void
    {
        if (! $user['totp_enabled'] || ! $user['totp_secret']) {
            return;
        }
        if (! is_string($totpCode) || $totpCode === '') {
            throw new ApiException(401, 'Invalid 2FA code');
        }
        if (! Totp::verify($totpCode, $user['totp_secret'])) {
            // A wrong code counts like a wrong password (a missing code does not: clients probe).
            $this->registerFailedLogin($user);
            throw new ApiException(401, 'Invalid 2FA code');
        }
    }

    // ── Sessions ───────────────────────────────────────────────────────────────

    /** @param array{ip?: ?string, ua?: ?string} $meta */
    public function issueSession(array $user, array $meta = [], bool $isRefresh = false, ?string $loginMethod = null): array
    {
        $roles = $user['roles'];
        $sessionMinutes = Settings::number($user['company_id'], 'security.session_timeout_minutes', 480);
        $minutes = max(5, $sessionMinutes);
        $accessToken = AccessToken::issue($user['id'], $user['company_id'], $roles, (int) round($minutes * 60));

        $refreshRaw = $user['id'].'.'.random_int(0, 999_999_999).'.'.self::nowMs();
        DB::table('refresh_tokens')->insert([
            'id' => Cuid::generate(),
            'user_id' => $user['id'],
            'token_hash' => self::hash($refreshRaw),
            'expires_at' => self::ts(now()->toImmutable()->addDays(SessionCookie::refreshTtlDays())),
            'ip_address' => $meta['ip'] ?? null,
            'user_agent' => $meta['ua'] ?? null,
            'created_at' => self::ts(),
        ]);

        // A silent refresh is not a new login: no lastLoginAt / LOGIN audit / login-session row.
        if (! $isRefresh) {
            $this->recordLogin($user, $meta, $loginMethod);
        }

        $mustEnable2fa = (bool) array_intersect($roles, ['SUPER_ADMIN', 'HR', 'ADMIN'])
            && ! $user['totp_enabled']
            && Settings::bool($user['company_id'], 'security.require_2fa_for_admins', false);

        return [
            'accessToken' => $accessToken,
            'refreshToken' => $refreshRaw,
            'forcePasswordChange' => (bool) $user['force_password_change'],
            'mustEnable2fa' => $mustEnable2fa,
            'expiresInMinutes' => $minutes,
            'user' => self::publicUser($user),
        ];
    }

    public static function publicUser(array $user): array
    {
        return [
            'id' => $user['id'],
            'companyId' => $user['company_id'],
            'loginId' => $user['login_id'],
            'email' => $user['email'],
            'mobile' => $user['mobile'],
            'displayName' => $user['display_name'],
            'roles' => $user['roles'],
            'employeeId' => $user['employee_id'],
            'moduleAccess' => $user['moduleAccess'],
            'totpEnabled' => (bool) $user['totp_enabled'],
            'forcePasswordChange' => (bool) $user['force_password_change'],
        ];
    }

    private function recordLogin(array $user, array $meta, ?string $loginMethod): void
    {
        DB::table('users')->where('id', $user['id'])->update(['last_login_at' => self::ts(), 'updated_at' => self::ts()]);
        try {
            Audit::log($user['company_id'], 'LOGIN', 'User', $user['id'], $user['id'],
                $loginMethod ? ['method' => $loginMethod] : null, $meta['ip'] ?? null, $meta['ua'] ?? null);
        } catch (\Throwable $e) {
            Log::error("Login audit failed for user {$user['id']}: ".$e->getMessage());
        }
        $parsed = UserAgent::parse($meta['ua'] ?? null);
        try {
            DB::table('login_sessions')->insert([
                'id' => Cuid::generate(),
                'company_id' => $user['company_id'],
                'user_id' => $user['id'],
                'login_at' => self::ts(),
                'ip_address' => $meta['ip'] ?? null,
                'user_agent' => $meta['ua'] ?? null,
                'device' => $parsed['device'],
                'browser' => $parsed['browser'],
                'is_online' => true,
            ]);
        } catch (\Throwable $e) {
            Log::error("Login session record failed for user {$user['id']}: ".$e->getMessage());
        }
    }

    public function refresh(string $refreshToken, array $meta): array
    {
        $stored = DB::table('refresh_tokens')->where('token_hash', self::hash($refreshToken))
            ->whereNull('revoked_at')->where('expires_at', '>', self::ts())->first();
        if (! $stored) {
            throw new ApiException(401, 'Invalid refresh token');
        }
        DB::table('refresh_tokens')->where('id', $stored->id)->update(['revoked_at' => self::ts()]);

        $user = self::loadUser(fn ($q) => $q->where('id', $stored->user_id));
        // Same statuses the JWT middleware accepts: no tokens for inactive/locked accounts.
        if (! $user || ! in_array($user['status'], ['ACTIVE', 'PENDING_PASSWORD_CHANGE'], true)) {
            throw new ApiException(401, 'Invalid refresh token');
        }

        return $this->issueSession($user, $meta, true);
    }

    public function logout(string $userId, ?string $refreshToken): array
    {
        $q = DB::table('refresh_tokens')->where('user_id', $userId)->whereNull('revoked_at');
        if ($refreshToken) {
            $q->where('token_hash', self::hash($refreshToken));
        }
        $q->update(['revoked_at' => self::ts()]);
        DB::table('login_sessions')->where('user_id', $userId)->where('is_online', true)
            ->update(['is_online' => false, 'logout_at' => self::ts()]);
        $companyId = DB::table('users')->where('id', $userId)->value('company_id');
        if ($companyId) {
            Audit::log($companyId, 'LOGOUT', 'User', $userId, $userId);
        }

        return ['message' => 'Logged out'];
    }

    public function me(string $userId, string $companyId): array
    {
        $user = self::loadUser(fn ($q) => $q->where('id', $userId)->where('company_id', $companyId));
        if (! $user) {
            throw new ApiException(401, 'Unauthorized');
        }

        return self::publicUser($user);
    }

    // ── 2FA ────────────────────────────────────────────────────────────────────

    private function findOrFail(string $userId, string $companyId): object
    {
        $u = DB::table('users')->where('id', $userId)->where('company_id', $companyId)->first();
        if (! $u) {
            throw new ApiException(404, 'Record not found.'); // Prisma findFirstOrThrow → P2025
        }

        return $u;
    }

    public function setup2faStart(string $userId, string $companyId): array
    {
        $user = $this->findOrFail($userId, $companyId);
        $secret = Totp::generateSecret();
        DB::table('users')->where('id', $user->id)->update([
            'totp_secret' => $secret, 'totp_enabled' => false, 'updated_at' => self::ts(),
        ]);
        $otpauth = Totp::uri($user->email ?? $user->mobile ?? $user->id, $secret);

        return ['secret' => $secret, 'otpauth' => $otpauth, 'qrDataUrl' => Totp::qrDataUrl($otpauth)];
    }

    public function setup2faConfirm(string $userId, string $companyId, string $totpCode): array
    {
        $user = $this->findOrFail($userId, $companyId);
        if (! $user->totp_secret || ! Totp::verify($totpCode, $user->totp_secret)) {
            throw new ApiException(400, 'Invalid TOTP code');
        }
        DB::table('users')->where('id', $user->id)->update(['totp_enabled' => true, 'updated_at' => self::ts()]);
        Audit::log($companyId, 'PERMISSION_CHANGE', 'User', $userId, $userId, ['event' => '2fa_enabled']);

        return ['totpEnabled' => true];
    }

    // ── Password / username ────────────────────────────────────────────────────

    public function changePassword(string $userId, string $companyId, string $current, string $next, ?string $confirm): array
    {
        if ($confirm !== null && $confirm !== $next) {
            throw new ApiException(400, 'Passwords do not match.');
        }
        $user = $this->findOrFail($userId, $companyId);
        if (! $user->password_hash || ! password_verify($current, $user->password_hash)) {
            throw new ApiException(400, 'Current password is incorrect');
        }
        if ($next === $current) {
            throw new ApiException(400, 'New password must be different from the current password.');
        }
        SecurityPolicy::validatePassword($companyId, $next);
        DB::table('users')->where('id', $user->id)->update([
            'password_hash' => self::bcrypt($next),
            'force_password_change' => false,
            'status' => 'ACTIVE',
            'updated_at' => self::ts(),
        ]);
        Audit::log($companyId, 'PASSWORD_RESET', 'User', $userId, $userId, ['event' => 'self_password_change']);

        return ['message' => 'Password updated'];
    }

    /**
     * bcrypt like Node (cost 12 via BCRYPT_ROUNDS; tests use 4), written as $2b$ so the Node API's
     * bcrypt library reads it unchanged.
     */
    public static function bcrypt(string $password): string
    {
        $cost = max(4, (int) config('hashing.bcrypt.rounds', 12));
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => $cost]);

        return str_starts_with($hash, '$2y$') ? '$2b$'.substr($hash, 4) : $hash;
    }

    public function changeUsername(string $userId, string $companyId, string $username, string $currentPassword): array
    {
        $nextLoginId = trim($username);
        if (mb_strlen($nextLoginId) < 5) {
            throw new ApiException(400, 'User ID must be at least 5 characters.');
        }
        $user = $this->findOrFail($userId, $companyId);
        if (ProtectedSuperAdmin::isProtected($user->login_id, $user->email)) {
            throw new ApiException(403, ProtectedSuperAdmin::MESSAGE);
        }
        if (! $user->password_hash || ! password_verify($currentPassword, $user->password_hash)) {
            throw new ApiException(400, 'Current password is incorrect');
        }
        if ($user->login_id === $nextLoginId) {
            return ['message' => 'User ID unchanged', 'username' => $user->login_id];
        }
        $taken = DB::table('users')->where('company_id', $companyId)->where('login_id', $nextLoginId)
            ->where('id', '!=', $userId)->exists();
        if ($taken) {
            throw new ApiException(400, 'User ID already in use');
        }
        DB::table('users')->where('id', $user->id)->update(['login_id' => $nextLoginId, 'updated_at' => self::ts()]);
        Audit::log($companyId, 'PERMISSION_CHANGE', 'User', $userId, $userId,
            ['event' => 'self_login_id_change', 'from' => $user->login_id, 'to' => $nextLoginId]);

        return ['message' => 'User ID updated', 'username' => $nextLoginId];
    }

    // ── First-run setup ────────────────────────────────────────────────────────

    public function getSetupStatus(?string $companyId = null): array
    {
        $resolved = $this->resolveCompanyId($companyId);
        $count = DB::table('users')->where('company_id', $resolved)->where('status', '!=', 'INACTIVE')
            ->whereExists(fn ($q) => $q->from('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->whereColumn('user_roles.user_id', 'users.id')->where('roles.code', 'SUPER_ADMIN'))
            ->count();

        return ['needsSetup' => $count === 0, 'webSetupAllowed' => $this->webSetupAllowed()];
    }

    /**
     * Off in production (APP_ENV=production, or NODE_ENV=production as in Node) unless
     * ALLOW_WEB_SETUP=true.
     */
    private function webSetupAllowed(): bool
    {
        $production = app()->environment('production') || config('auth.eitf.node_env') === 'production';

        return ! $production || (string) config('auth.eitf.allow_web_setup') === 'true';
    }

    public function setupSuperAdmin(array $dto, array $meta): array
    {
        $companyId = $this->resolveCompanyId($dto['companyId'] ?? null);
        $status = $this->getSetupStatus($companyId);
        if (! $status['needsSetup']) {
            throw new ApiException(403, 'System is already configured.');
        }
        if (! $status['webSetupAllowed']) {
            throw new ApiException(403, 'Web setup is disabled in production. Create the first Super Admin on the server: docker compose exec api npx tsx prisma/super-admin.ts create');
        }
        if ($dto['password'] !== $dto['confirmPassword']) {
            throw new ApiException(400, 'Passwords do not match.');
        }
        SecurityPolicy::validatePassword($companyId, $dto['password']);

        $email = trim($dto['email']);
        $roleId = DB::table('roles')->where('company_id', $companyId)->where('code', 'SUPER_ADMIN')->value('id');
        if (! $roleId) {
            throw new ApiException(400, 'Super Admin role missing. Run database seed first.');
        }
        if (DB::table('users')->where('company_id', $companyId)->where('email', $email)->exists()) {
            throw new ApiException(400, 'Email already in use');
        }
        $loginId = $this->nextLoginId($companyId, 'SA');
        $displayName = trim((string) ($dto['displayName'] ?? '')) ?: 'Super Admin';
        $userId = $this->createUser($companyId, $loginId, $email, trim($dto['mobile']), $dto['password'], $displayName, $roleId);

        Audit::log($companyId, 'PERMISSION_CHANGE', 'User', $userId, $userId,
            ['event' => 'initial_super_admin_setup'], $meta['ip'] ?? null, $meta['ua'] ?? null);

        return $this->issueSession(self::loadUser(fn ($q) => $q->where('id', $userId)), $meta);
    }

    private function createUser(string $companyId, string $loginId, string $email, string $mobile, string $password, string $displayName, string $roleId): string
    {
        return DB::transaction(function () use ($companyId, $loginId, $email, $mobile, $password, $displayName, $roleId) {
            $id = Cuid::generate();
            $now = self::ts();
            DB::table('users')->insert([
                'id' => $id, 'company_id' => $companyId, 'login_id' => $loginId, 'email' => $email,
                'mobile' => $mobile, 'password_hash' => self::bcrypt($password), 'display_name' => $displayName,
                'status' => 'ACTIVE', 'force_password_change' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('user_roles')->insert(['id' => Cuid::generate(), 'user_id' => $id, 'role_id' => $roleId, 'created_at' => $now]);

            return $id;
        });
    }

    // ── Admin (HR) accounts ────────────────────────────────────────────────────

    private function assertSuperAdmin(AuthUser $actor): void
    {
        if (! in_array('SUPER_ADMIN', $actor->roles, true)) {
            throw new ApiException(403, 'Only Super Admin can manage admin accounts.');
        }
    }

    public function listAdminUsers(AuthUser $actor): array
    {
        $this->assertSuperAdmin($actor);
        $ids = DB::table('users')->where('company_id', $actor->companyId)->whereNull('employee_id')
            ->whereExists(fn ($q) => $q->from('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->whereColumn('user_roles.user_id', 'users.id')->whereIn('roles.code', ['SUPER_ADMIN', 'HR']))
            ->orderBy('created_at')->pluck('id');

        return $ids->map(function ($id) {
            $u = self::loadUser(fn ($q) => $q->where('id', $id));

            return [
                'id' => $u['id'],
                'loginId' => $u['login_id'],
                'email' => $u['email'],
                'mobile' => $u['mobile'],
                'displayName' => $u['display_name'],
                'status' => $u['status'],
                'roles' => $u['roles'],
                'roleLabels' => $u['roleNames'],
                'createdAt' => self::iso($u['created_at']),
                'lastLoginAt' => self::iso($u['last_login_at']),
            ];
        })->all();
    }

    public function createAdminUser(AuthUser $actor, array $dto): array
    {
        $this->assertSuperAdmin($actor);
        if ($dto['password'] !== $dto['confirmPassword']) {
            throw new ApiException(400, 'Passwords do not match.');
        }
        SecurityPolicy::validatePassword($actor->companyId, $dto['password']);

        $email = trim($dto['email']);
        if (DB::table('users')->where('company_id', $actor->companyId)->where('email', $email)->exists()) {
            throw new ApiException(400, 'Email already in use');
        }
        $roleId = DB::table('roles')->where('company_id', $actor->companyId)->where('code', 'HR')->value('id');
        if (! $roleId) {
            throw new ApiException(400, 'HR role missing');
        }
        $loginId = $this->nextLoginId($actor->companyId, 'HR');
        // Super Admin chose this password; the HR user must replace it at first login.
        $id = $this->createUser($actor->companyId, $loginId, $email, trim($dto['mobile']), $dto['password'], trim($dto['displayName']), $roleId);

        Audit::log($actor->companyId, 'PERMISSION_CHANGE', 'User', $id, $actor->id,
            ['event' => 'hr_account_created', 'email' => $email, 'loginId' => $loginId]);

        return ['id' => $id, 'loginId' => $loginId, 'email' => $email, 'displayName' => trim($dto['displayName']), 'roles' => ['HR']];
    }

    public function deactivateAdminUser(AuthUser $actor, string $userId): array
    {
        $this->assertSuperAdmin($actor);
        $user = self::loadUser(fn ($q) => $q->where('id', $userId)->where('company_id', $actor->companyId));
        if (! $user) {
            throw new ApiException(400, 'User not found');
        }
        if (ProtectedSuperAdmin::isProtected($user['login_id'], $user['email'])) {
            throw new ApiException(403, ProtectedSuperAdmin::MESSAGE);
        }
        if ($actor->id === $userId) {
            throw new ApiException(400, 'You cannot deactivate your own account.');
        }
        if (in_array('SUPER_ADMIN', $user['roles'], true)) {
            throw new ApiException(403, 'Super Admin accounts cannot be deactivated through this action.');
        }
        if (! in_array('HR', $user['roles'], true)) {
            throw new ApiException(400, 'Only HR admin accounts can be deactivated here.');
        }
        DB::table('refresh_tokens')->where('user_id', $userId)->whereNull('revoked_at')->update(['revoked_at' => self::ts()]);
        DB::table('users')->where('id', $userId)->update(['status' => 'INACTIVE', 'locked_at' => self::ts(), 'updated_at' => self::ts()]);
        Audit::log($actor->companyId, 'PERMISSION_CHANGE', 'User', $userId, $actor->id, ['event' => 'hr_account_deactivated']);

        return ['id' => $userId, 'status' => 'INACTIVE'];
    }
}
