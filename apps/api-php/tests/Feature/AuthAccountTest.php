<?php

namespace Tests\Feature;

use App\Services\Auth\Totp;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fixtures;

/** me, 2FA enrolment, password/username change, first-run setup and HR admin accounts. */
class AuthAccountTest extends AuthTestCase
{
    public function test_me_shape(): void
    {
        $u = $this->user('HR', null, ['login_id' => 'HR001', 'mobile' => '9876543210']);
        $r = $this->getJson('/api/v1/auth/me', $this->authHeaders($u))->assertOk();
        $this->assertSame([
            'id' => $u->id, 'companyId' => $this->co->id, 'loginId' => 'HR001', 'email' => $u->email,
            'mobile' => '9876543210', 'displayName' => $u->display_name, 'roles' => ['HR'], 'employeeId' => null,
            'moduleAccess' => [], 'totpEnabled' => false, 'forcePasswordChange' => false,
        ], $r->json());
    }

    public function test_2fa_setup_and_confirm(): void
    {
        $u = $this->user('EMPLOYEE');
        $h = $this->authHeaders($u);
        $r = $this->postJson('/api/v1/auth/2fa/setup', [], $h)->assertStatus(201);
        $this->assertSame(['secret', 'otpauth', 'qrDataUrl'], array_keys($r->json()));
        $secret = $r->json('secret');
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        $this->assertStringStartsWith('otpauth://totp/EITF%20HRMS:', $r->json('otpauth'));
        $this->assertStringContainsString('secret='.$secret, $r->json('otpauth'));
        $this->assertStringStartsWith('data:image/png;base64,', $r->json('qrDataUrl'));
        $this->assertSame($secret, $this->userRow($u->id)->totp_secret);

        $bad = Totp::generate($secret) === '000000' ? '111111' : '000000';
        $this->assertApiError($this->postJson('/api/v1/auth/2fa/confirm', ['totpCode' => $bad], $h), 400, '/^Invalid TOTP code$/');
        $this->assertApiError($this->postJson('/api/v1/auth/2fa/confirm', ['totpCode' => '123'], $h), 400, '/^totpCode must be longer than or equal to 6 characters$/');
        $this->postJson('/api/v1/auth/2fa/confirm', ['totpCode' => Totp::generate($secret)], $h)->assertStatus(201);
        $this->assertTrue((bool) $this->userRow($u->id)->totp_enabled);
    }

    public function test_change_password_rules(): void
    {
        $u = $this->user('EMPLOYEE', null, ['login_id' => 'EMP001']);
        $h = $this->authHeaders($u);
        $post = fn (array $b) => $this->postJson('/api/v1/auth/password/change', $b, $h);
        $this->assertApiError($post(['currentPassword' => self::PASSWORD, 'newPassword' => 'Abcdefgh12', 'confirmPassword' => 'Abcdefgh13']), 400, '/^Passwords do not match\.$/');
        $this->assertApiError($post(['currentPassword' => 'wrongwrong', 'newPassword' => 'Abcdefgh12', 'confirmPassword' => 'Abcdefgh12']), 400, '/^Current password is incorrect$/');
        $this->assertApiError($post(['currentPassword' => self::PASSWORD, 'newPassword' => self::PASSWORD, 'confirmPassword' => self::PASSWORD]), 400, '/^New password must be different from the current password\.$/');
        $this->assertApiError($post(['currentPassword' => self::PASSWORD, 'newPassword' => 'Abcdefg12', 'confirmPassword' => 'Abcdefg12']), 400, '/^Password must be at least 10 characters$/');
        $this->assertApiError($post(['currentPassword' => self::PASSWORD, 'newPassword' => 'abcdefgh12', 'confirmPassword' => 'abcdefgh12']), 400, '/^Password must include an uppercase letter$/');
        $this->assertApiError($post(['currentPassword' => self::PASSWORD, 'newPassword' => 'Abcdefghij', 'confirmPassword' => 'Abcdefghij']), 400, '/^Password must include a number$/');
        $this->setting('security.password_require_special', true);
        $this->assertApiError($post(['currentPassword' => self::PASSWORD, 'newPassword' => 'Abcdefgh12', 'confirmPassword' => 'Abcdefgh12']), 400, '/^Password must include a special character$/');
        $this->assertApiError($post(['newPassword' => 'short']), 400,
            '/^currentPassword must be a string, newPassword must be longer than or equal to 8 characters, confirmPassword must be longer than or equal to 8 characters, confirmPassword must be a string$/');

        DB::table('users')->where('id', $u->id)->update(['force_password_change' => true, 'status' => 'PENDING_PASSWORD_CHANGE']);
        $post(['currentPassword' => self::PASSWORD, 'newPassword' => 'Abcdefgh1!', 'confirmPassword' => 'Abcdefgh1!'])->assertStatus(201);
        $row = $this->userRow($u->id);
        $this->assertFalse((bool) $row->force_password_change);
        $this->assertSame('ACTIVE', $row->status);
        $this->assertStringStartsWith('$2b$', $row->password_hash);
        $this->login('EMP001', 'Abcdefgh1!')->assertStatus(201);
        $this->assertTrue(DB::table('audit_logs')->where('actor_id', $u->id)->where('action', 'PASSWORD_RESET')->exists());
    }

    public function test_change_username(): void
    {
        $u = $this->user('EMPLOYEE', null, ['login_id' => 'EMP001']);
        $other = $this->user('EMPLOYEE', null, ['login_id' => 'TAKEN1']);
        $h = $this->authHeaders($u);
        $post = fn (array $b) => $this->postJson('/api/v1/auth/username/change', $b, $h);
        $this->assertApiError($post(['username' => 'abcd', 'currentPassword' => self::PASSWORD]), 400, '/^username must be longer than or equal to 5 characters$/');
        $this->assertApiError($post(['username' => '  abcd  ', 'currentPassword' => self::PASSWORD]), 400, '/^User ID must be at least 5 characters\.$/');
        $this->assertApiError($post(['username' => 'NEWID1', 'currentPassword' => 'nopenope']), 400, '/^Current password is incorrect$/');
        $this->assertApiError($post(['username' => 'TAKEN1', 'currentPassword' => self::PASSWORD]), 400, '/^User ID already in use$/');
        $post(['username' => 'EMP001', 'currentPassword' => self::PASSWORD])->assertStatus(201)->assertExactJson(['message' => 'User ID unchanged', 'username' => 'EMP001']);
        $post(['username' => 'NEWID1', 'currentPassword' => self::PASSWORD])->assertStatus(201)->assertExactJson(['message' => 'User ID updated', 'username' => 'NEWID1']);

        $sa = $this->user('SUPER_ADMIN', null, ['login_id' => 'superadmin']);
        $this->assertApiError($this->postJson('/api/v1/auth/username/change', ['username' => 'other1', 'currentPassword' => self::PASSWORD], $this->authHeaders($sa)),
            403, '/primary Super Admin account is protected/');
        $this->assertNotNull($other);
    }

    public function test_first_run_setup(): void
    {
        $co = $this->co;
        Fixtures::role($co, 'SUPER_ADMIN');
        $this->getJson('/api/v1/auth/setup/status')->assertOk()->assertExactJson(['needsSetup' => true, 'webSetupAllowed' => true]);

        $body = ['email' => 'owner@example.test', 'mobile' => '9876543210', 'password' => 'Str0ngPassw0rd', 'confirmPassword' => 'Str0ngPassw0rd', 'companyId' => $co->id];
        $this->assertApiError($this->postJson('/api/v1/auth/setup/super-admin', ['confirmPassword' => 'x'] + $body), 400, '/^confirmPassword must be longer than or equal to 8 characters$/');
        $this->assertApiError($this->postJson('/api/v1/auth/setup/super-admin', ['confirmPassword' => 'Different123'] + $body), 400, '/^Passwords do not match\.$/');
        $this->assertApiError($this->postJson('/api/v1/auth/setup/super-admin', ['password' => 'weakweakweak', 'confirmPassword' => 'weakweakweak'] + $body), 400, '/uppercase/');

        \Illuminate\Support\Facades\Cache::flush(); // 3/min throttle on this route
        $r = $this->postJson('/api/v1/auth/setup/super-admin', $body, ['X-Client' => 'web'])->assertStatus(201);
        $r->assertJsonPath('forcePasswordChange', true)->assertJsonPath('user.loginId', 'SA001')
            ->assertJsonPath('user.displayName', 'Super Admin')->assertJsonPath('user.roles', ['SUPER_ADMIN']);
        $this->assertArrayNotHasKey('refreshToken', $r->json());

        $this->getJson('/api/v1/auth/setup/status')->assertJsonPath('needsSetup', false);
        $this->assertApiError($this->postJson('/api/v1/auth/setup/super-admin', $body), 403, '/^System is already configured\.$/');
    }

    public function test_web_setup_disabled_in_production(): void
    {
        Fixtures::role($this->co, 'SUPER_ADMIN');
        config(['auth.eitf.node_env' => 'production']);
        $this->getJson('/api/v1/auth/setup/status')->assertJsonPath('webSetupAllowed', false);
        $this->assertApiError($this->postJson('/api/v1/auth/setup/super-admin', [
            'email' => 'owner@example.test', 'mobile' => '9876543210', 'password' => 'Str0ngPassw0rd', 'confirmPassword' => 'Str0ngPassw0rd', 'companyId' => $this->co->id,
        ]), 403, '/^Web setup is disabled in production/');
        config(['auth.eitf.allow_web_setup' => 'true']);
        $this->getJson('/api/v1/auth/setup/status')->assertJsonPath('webSetupAllowed', true);
    }

    public function test_admin_users_crud(): void
    {
        $sa = $this->user('SUPER_ADMIN', null, ['login_id' => 'SA001']);
        Fixtures::role($this->co, 'HR');
        $h = $this->authHeaders($sa);

        $body = ['email' => 'hr@example.test', 'mobile' => '9876500001', 'displayName' => ' HR One ', 'password' => 'HrPassw0rd1', 'confirmPassword' => 'HrPassw0rd1', 'role' => 'HR'];
        $this->assertApiError($this->postJson('/api/v1/auth/admin-users', ['role' => 'ADMIN'] + $body, $h), 400, '/^role must be one of the following values: HR$/');
        $created = $this->postJson('/api/v1/auth/admin-users', $body, $h)->assertStatus(201);
        $created->assertJsonPath('loginId', 'HR001')->assertJsonPath('displayName', 'HR One')->assertJsonPath('roles', ['HR']);
        $this->assertSame(['id', 'loginId', 'email', 'displayName', 'roles'], array_keys($created->json()));
        $this->assertApiError($this->postJson('/api/v1/auth/admin-users', $body, $h), 400, '/^Email already in use$/');
        $hrId = $created->json('id');
        $this->assertTrue((bool) $this->userRow($hrId)->force_password_change);

        $list = $this->getJson('/api/v1/auth/admin-users', $h)->assertOk()->json();
        $this->assertSame(['SA001', 'HR001'], array_column($list, 'loginId'));
        $this->assertSame(['id', 'loginId', 'email', 'mobile', 'displayName', 'status', 'roles', 'roleLabels', 'createdAt', 'lastLoginAt'], array_keys($list[1]));
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $list[1]['createdAt']);

        // HR (not SUPER_ADMIN) is refused by the role gate.
        $this->assertApiError($this->getJson('/api/v1/auth/admin-users', $this->authHeaders($hrId)), 403);

        $this->assertApiError($this->deleteJson("/api/v1/auth/admin-users/{$sa->id}", [], $h), 400, '/^You cannot deactivate your own account\.$/');
        $this->assertApiError($this->deleteJson('/api/v1/auth/admin-users/nope', [], $h), 400, '/^User not found$/');
        $this->deleteJson("/api/v1/auth/admin-users/{$hrId}", [], $h)->assertOk()->assertExactJson(['id' => $hrId, 'status' => 'INACTIVE']);
        $this->assertSame('INACTIVE', $this->userRow($hrId)->status);
    }
}
