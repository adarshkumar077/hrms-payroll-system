<?php

namespace Tests\Feature;

use App\Services\Auth\AccessToken;
use App\Services\Auth\AuthService;
use App\Services\Auth\Totp;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fixtures;

/** Port of apps/api/src/auth/auth.service.spec.ts (loginPassword) over HTTP, plus endpoint checks. */
class AuthLoginTest extends AuthTestCase
{
    public function test_login_success_issues_tokens_resets_counters_and_audits(): void
    {
        $u = $this->user('EMPLOYEE', null, ['login_id' => 'EMP001', 'failed_login_attempts' => 2]);
        DB::table('user_module_access')->insert(['id' => \App\Support\Cuid::generate(), 'user_id' => $u->id, 'module_key' => 'attendance', 'can_access' => true, 'updated_at' => now()]);

        $r = $this->login('emp001')->assertStatus(201);
        $r->assertJsonPath('user.id', $u->id)
            ->assertJsonPath('user.roles', ['EMPLOYEE'])
            ->assertJsonPath('user.moduleAccess', ['attendance'])
            ->assertJsonPath('user.loginId', 'EMP001')
            ->assertJsonPath('forcePasswordChange', false)
            ->assertJsonPath('mustEnable2fa', false)
            ->assertJsonPath('expiresInMinutes', 480);
        $this->assertSame(
            ['id', 'companyId', 'loginId', 'email', 'mobile', 'displayName', 'roles', 'employeeId', 'moduleAccess', 'totpEnabled', 'forcePasswordChange'],
            array_keys($r->json('user')),
        );
        $this->assertSame(['accessToken', 'refreshToken', 'forcePasswordChange', 'mustEnable2fa', 'expiresInMinutes', 'user'], array_keys($r->json()));
        $this->assertSame(0, $this->userRow($u->id)->failed_login_attempts);
        $this->assertNotNull($this->userRow($u->id)->last_login_at);

        // Refresh token stored as sha256 hex, never raw (same as Node).
        $rt = $r->json('refreshToken');
        $this->assertMatchesRegularExpression('/^'.preg_quote($u->id).'\.\d+\.\d+$/', $rt);
        $this->assertTrue(DB::table('refresh_tokens')->where('user_id', $u->id)->where('token_hash', hash('sha256', $rt))->exists());
        $this->assertTrue(DB::table('audit_logs')->where('actor_id', $u->id)->where('action', 'LOGIN')->whereNull('metadata')->exists());
        $this->assertSame(1, DB::table('login_sessions')->where('user_id', $u->id)->where('is_online', true)->count());

        // The access token is a Nest-compatible HS256 JWT accepted by every auth.jwt route.
        $claims = AccessToken::decode($r->json('accessToken'));
        $this->assertSame(['sub' => $u->id, 'companyId' => $this->co->id], $claims);
        $this->getJson('/api/v1/auth/me', $this->bearer($r->json('accessToken')))->assertOk()->assertJsonPath('id', $u->id);
    }

    public function test_login_by_email_case_insensitively_and_legacy_email_field(): void
    {
        $u = $this->user('EMPLOYEE', null, ['email' => 'emp@example.test']);
        $this->postJson('/api/v1/auth/login', ['email' => 'EMP@example.test', 'password' => self::PASSWORD, 'companyId' => $this->co->id])
            ->assertStatus(201)->assertJsonPath('user.id', $u->id);
    }

    public function test_login_by_employee_code_and_by_mobile(): void
    {
        $emp = Fixtures::employee($this->co, ['employee_code' => 'EITF042', 'mobile' => '9876500042']);
        $u = $this->user('EMPLOYEE', $emp, ['login_id' => null]);
        $this->login('eitf042')->assertStatus(201)->assertJsonPath('user.id', $u->id);
        $this->login('+91 98765-00042')->assertStatus(201)->assertJsonPath('user.id', $u->id);
    }

    public function test_node_bcrypt_2b_hash_verifies(): void
    {
        // Hash format written by Node's bcrypt (demo DB): $2b$, cost 10.
        $hash = '$2b$'.substr(password_hash('Demo@1234', PASSWORD_BCRYPT, ['cost' => 10]), 4);
        $this->assertStringStartsWith('$2b$10$', $hash);
        $u = $this->user('HR', null, ['login_id' => 'HR001', 'password_hash' => $hash]);
        $this->login('HR001', 'Demo@1234')->assertStatus(201)->assertJsonPath('user.id', $u->id);
        // And hashes PHP writes are $2b$ too, so Node can read them.
        $this->assertStringStartsWith('$2b$', AuthService::bcrypt('x'));
    }

    public function test_validation_and_missing_identifier(): void
    {
        $this->assertApiError($this->postJson('/api/v1/auth/login', ['password' => self::PASSWORD]), 400, '/^Provide a User ID or email address$/');
        $this->assertApiError(
            $this->postJson('/api/v1/auth/login', ['identifier' => 'ab', 'password' => 'x', 'extra' => 1]),
            400,
            '/^property extra should not exist, identifier must be longer than or equal to 3 characters, password must be longer than or equal to 5 characters$/',
        );
        $this->assertApiError($this->postJson('/api/v1/auth/login', ['identifier' => 'abc']), 400,
            '/^password must be longer than or equal to 5 characters, password must be a string$/');
    }

    public function test_wrong_password_generic_401_counted_and_audited(): void
    {
        $u = $this->user('EMPLOYEE', null, ['login_id' => 'EMP001']);
        $this->assertApiError($this->login('EMP001', 'nopenope'), 401, '/^Invalid User ID\/Email or Password\.$/');
        $this->assertSame(1, $this->userRow($u->id)->failed_login_attempts);
        $this->assertTrue(DB::table('audit_logs')->where('actor_id', $u->id)->where('action', 'LOGIN_FAILED')->exists());
        $this->assertSame(0, DB::table('refresh_tokens')->where('user_id', $u->id)->count());
    }

    public function test_unknown_user_and_user_without_password(): void
    {
        $this->assertApiError($this->login('ghost'), 401, '/Invalid User ID/');
        $this->user('EMPLOYEE', null, ['login_id' => 'NOPASS', 'password_hash' => null]);
        $this->assertApiError($this->login('NOPASS'), 401, '/Invalid User ID/');
    }

    public function test_inactive_account_is_403(): void
    {
        $u = $this->user('EMPLOYEE', null, ['login_id' => 'EMP001', 'status' => 'INACTIVE']);
        $this->assertApiError($this->login('EMP001'), 403, '/inactive/');
        $this->assertSame(0, DB::table('refresh_tokens')->where('user_id', $u->id)->count());
    }

    public function test_linked_inactive_employee_profile_is_rejected(): void
    {
        $emp = Fixtures::employee($this->co, ['is_active' => false]);
        $this->user('EMPLOYEE', $emp, ['login_id' => 'EMP001']);
        $this->assertApiError($this->login('EMP001'), 401, '/^Employee profile is inactive\. Contact HR or Super Admin\.$/');

        $active = Fixtures::employee($this->co);
        $this->user('EMPLOYEE', $active, ['login_id' => 'EMP002']);
        $this->login('EMP002')->assertStatus(201)->assertJsonPath('user.employeeId', $active->id);
    }

    public function test_lockout_after_configured_failures(): void
    {
        $this->setting('security.max_failed_logins', 3);
        $u = $this->user('EMPLOYEE', null, ['login_id' => 'EMP001']);
        for ($i = 0; $i < 3; $i++) {
            $this->login('EMP001', 'badbad')->assertStatus(401);
        }
        $row = $this->userRow($u->id);
        $this->assertSame('LOCKED', $row->status);
        $this->assertNotNull($row->locked_at);
        $this->assertApiError($this->login('EMP001'), 403, '/^Account locked after too many failed attempts\. Try again in about 30 minute\(s\), or ask HR to unlock\.$/');
    }

    public function test_lockout_defaults_to_5_failures(): void
    {
        $u = $this->user('EMPLOYEE', null, ['login_id' => 'EMP001']);
        for ($i = 0; $i < 4; $i++) {
            $this->login('EMP001', 'badbad')->assertStatus(401);
        }
        $this->assertSame('ACTIVE', $this->userRow($u->id)->status);
        $this->login('EMP001', 'badbad')->assertStatus(401);
        $this->assertSame('LOCKED', $this->userRow($u->id)->status);
    }

    public function test_lock_auto_expires_after_cool_down(): void
    {
        $u = $this->user('EMPLOYEE', null, ['login_id' => 'EMP001', 'status' => 'LOCKED', 'failed_login_attempts' => 5, 'locked_at' => now()->subMinutes(31)]);
        $this->login('EMP001')->assertStatus(201);
        $row = $this->userRow($u->id);
        $this->assertSame('ACTIVE', $row->status);
        $this->assertNull($row->locked_at);
    }

    public function test_lock_inside_window_and_hr_lock(): void
    {
        $this->user('EMPLOYEE', null, ['login_id' => 'EMP001', 'status' => 'LOCKED', 'locked_at' => now()->subMinute()]);
        $this->login('EMP001')->assertStatus(403);
        $this->user('EMPLOYEE', null, ['login_id' => 'EMP002', 'status' => 'LOCKED', 'locked_at' => null]);
        $this->assertApiError($this->login('EMP002'), 403, '/Contact HR/');
    }

    public function test_2fa_login_paths(): void
    {
        $secret = Totp::generateSecret();
        $u = $this->user('EMPLOYEE', null, ['login_id' => 'EMP001', 'totp_enabled' => true, 'totp_secret' => $secret]);
        $this->assertApiError($this->login('EMP001'), 401, '/^Invalid 2FA code$/');
        $this->assertSame(0, $this->userRow($u->id)->failed_login_attempts, 'a missing code is not counted');

        $good = Totp::generate($secret);
        $bad = $good === '000000' ? '111111' : '000000';
        $this->login('EMP001', self::PASSWORD, ['totpCode' => $bad])->assertStatus(401);
        $this->assertSame(1, $this->userRow($u->id)->failed_login_attempts, 'a wrong code counts like a wrong password');

        $this->assertApiError($this->login('EMP001', 'wrongpass', ['totpCode' => $good]), 401, '/Invalid User ID/');

        $this->login('EMP001', self::PASSWORD, ['totpCode' => $good])->assertStatus(201)->assertJsonPath('user.totpEnabled', true);
    }

    public function test_repeated_wrong_totp_locks(): void
    {
        $this->setting('security.max_failed_logins', 3);
        $secret = Totp::generateSecret();
        $u = $this->user('EMPLOYEE', null, ['login_id' => 'EMP001', 'totp_enabled' => true, 'totp_secret' => $secret]);
        $bad = Totp::generate($secret) === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 3; $i++) {
            $this->login('EMP001', self::PASSWORD, ['totpCode' => $bad]);
        }
        $this->assertSame('LOCKED', $this->userRow($u->id)->status);
    }

    public function test_must_enable_2fa_flag(): void
    {
        $this->setting('security.require_2fa_for_admins', true);
        $this->user('HR', null, ['login_id' => 'HR001']);
        $this->user('EMPLOYEE', null, ['login_id' => 'EMP001']);
        $this->login('HR001')->assertJsonPath('mustEnable2fa', true);
        $this->login('EMP001')->assertJsonPath('mustEnable2fa', false);
    }

    public function test_session_timeout_setting_drives_expiry(): void
    {
        $this->setting('security.session_timeout_minutes', 2);
        $this->user('EMPLOYEE', null, ['login_id' => 'EMP001']);
        $r = $this->login('EMP001')->assertJsonPath('expiresInMinutes', 5);
        $payload = json_decode(base64_decode(strtr(explode('.', $r->json('accessToken'))[1], '-_', '+/')), true);
        $this->assertSame(300, $payload['exp'] - $payload['iat']);
    }

    public function test_failed_login_limiter_per_ip_429(): void
    {
        config(['auth.eitf.failed_login_limit' => 3]);
        for ($i = 0; $i < 3; $i++) {
            $this->login('ghost'.$i)->assertStatus(401);
        }
        $this->assertApiError($this->login('ghost'), 429, '/^Too many failed sign-in attempts from this network\. Try again in a few minutes\.$/');
    }

    public function test_route_throttle_is_429_with_nest_message(): void
    {
        config(['auth.eitf.login_per_minute' => 2]);
        $this->refreshApplicationRoutes();
        $this->login('ghost')->assertStatus(401);
        $this->login('ghost')->assertStatus(401);
        $this->assertApiError($this->login('ghost'), 429, '/^ThrottlerException: Too Many Requests$/');
    }

    private function refreshApplicationRoutes(): void
    {
        $router = $this->app['router'];
        $router->setRoutes(new \Illuminate\Routing\RouteCollection);
        $router->prefix('api/v1')->middleware('api')->group(base_path('routes/api.php'));
    }

    public function test_unknown_company_is_400(): void
    {
        $this->assertApiError($this->postJson('/api/v1/auth/login', ['identifier' => 'abc', 'password' => 'xxxxx', 'companyId' => 'nope']), 400, '/^Invalid company$/');
    }
}
