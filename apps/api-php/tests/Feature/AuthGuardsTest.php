<?php

namespace Tests\Feature;

use App\Services\Auth\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * The global guard chain appended to `auth.jwt` (PasswordChangeGuard, IpAllowlistGuard,
 * Require2faGuard) as seen by any module route, plus the guard parts of session-cookie.spec.ts.
 */
class AuthGuardsTest extends AuthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // A route of "another module": just auth.jwt.
        Route::middleware('auth.jwt')->get('api/v1/_test/list', fn () => response()->json([]));
        Route::middleware(['auth.jwt', 'roles:HR'])->get('api/v1/_test/hr', fn () => response()->json(['ok' => true]));
    }

    public function test_password_change_guard_blocks_other_routes_and_allows_the_four(): void
    {
        $u = $this->user('SUPER_ADMIN', null, ['force_password_change' => true]);
        $h = $this->authHeaders($u);
        foreach ([['GET', '/api/v1/_test/list'], ['POST', '/api/v1/auth/2fa/setup'], ['POST', '/api/v1/auth/username/change'], ['GET', '/api/v1/auth/admin-users']] as [$m, $url]) {
            $this->assertApiError($this->json($m, $url, [], $h), 403, '/^You must change your password before continuing\.$/', 'PASSWORD_CHANGE_REQUIRED');
        }
        $this->getJson('/api/v1/auth/me', $h)->assertOk()->assertJsonPath('forcePasswordChange', true);
        $this->postJson('/api/v1/auth/password/change', ['currentPassword' => self::PASSWORD, 'newPassword' => 'NewPassw0rd1', 'confirmPassword' => 'NewPassw0rd1'], $h)
            ->assertStatus(201)->assertExactJson(['message' => 'Password updated']);
        // Flag is re-read per request: same token now passes.
        $this->getJson('/api/v1/_test/list', $h)->assertOk();
        $this->postJson('/api/v1/auth/logout', [], $h)->assertStatus(201);
    }

    public function test_password_change_guard_runs_before_roles(): void
    {
        $emp = $this->user('EMPLOYEE', null, ['force_password_change' => true]);
        $this->getJson('/api/v1/_test/hr', $this->authHeaders($emp))->assertStatus(403)->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');
    }

    public function test_ip_allowlist_for_authenticated_routes(): void
    {
        $u = $this->user('HR');
        $this->setting('security.ip_allowlist', ['203.0.113.5', '10.1.*']);
        $h = $this->authHeaders($u);
        $this->assertApiError($this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->getJson('/api/v1/_test/list', $h), 403, '/^IP 198\.51\.100\.9 is not on the allow-list$/');
        // A spoofed X-Forwarded-For does not grant access (no trusted proxy).
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->getJson('/api/v1/_test/list', $h + ['X-Forwarded-For' => '203.0.113.5'])->assertStatus(403);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])->getJson('/api/v1/_test/list', $h)->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])->getJson('/api/v1/_test/list', $h)->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->getJson('/api/v1/_test/list', $h)->assertOk();
    }

    public function test_ip_allowlist_on_public_auth_routes_uses_body_company(): void
    {
        $this->user('EMPLOYEE', null, ['login_id' => 'EMP001']);
        $this->setting('security.ip_allowlist', '203.0.113.5, 203.0.113.6');
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9']);
        $this->assertApiError($this->login('EMP001'), 403, '/not on the allow-list/');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.6']);
        $this->login('EMP001')->assertStatus(201);
    }

    public function test_require_2fa_for_admins(): void
    {
        $this->setting('security.require_2fa_for_admins', true);
        $hr = $this->user('HR');
        $h = $this->authHeaders($hr);
        $this->assertApiError($this->getJson('/api/v1/_test/list', $h), 403,
            '/^2FA is required for Super Admin\/HR\. Complete setup via POST \/auth\/2fa\/setup and \/auth\/2fa\/confirm\.$/');
        $this->getJson('/api/v1/auth/me', $h)->assertOk();

        // Enrol through the exempt 2FA routes, then everything opens up.
        $setup = $this->postJson('/api/v1/auth/2fa/setup', [], $h)->assertStatus(201);
        $this->postJson('/api/v1/auth/2fa/confirm', ['totpCode' => Totp::generate($setup->json('secret'))], $h)
            ->assertStatus(201)->assertExactJson(['totpEnabled' => true]);
        $this->getJson('/api/v1/_test/list', $h)->assertOk();

        // Employees are never blocked.
        $this->getJson('/api/v1/_test/list', $this->authHeaders($this->user('EMPLOYEE')))->assertOk();
    }

    public function test_public_routes_need_no_token(): void
    {
        $this->getJson('/api/v1/auth/otp/status')->assertOk();
        $this->getJson('/api/v1/auth/setup/status')->assertOk();
    }
}
