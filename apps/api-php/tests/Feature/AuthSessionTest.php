<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** Port of apps/api/src/auth/session-cookie.spec.ts (transport) against the real service + DB. */
class AuthSessionTest extends AuthTestCase
{
    private function setCookie(TestResponse $r): ?string
    {
        foreach ($r->headers->all('set-cookie') as $c) {
            if (str_starts_with($c, 'eitf_rt=')) {
                return $c;
            }
        }

        return null;
    }

    private function cookieValue(TestResponse $r): ?string
    {
        $c = $this->setCookie($r);

        return $c === null ? null : urldecode(substr(explode(';', $c)[0], strlen('eitf_rt=')));
    }

    private function postWithCookie(string $path, string $rt, array $headers = [], array $body = []): TestResponse
    {
        return $this->withCredentials()->withUnencryptedCookie('eitf_rt', $rt)->postJson($path, $body, $headers);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->user('EMPLOYEE', null, ['login_id' => 'EMP001']);
    }

    public function test_web_login_sets_httponly_secure_strict_cookie_and_omits_refresh_token(): void
    {
        $r = $this->login('EMP001', self::PASSWORD, [], ['X-Client' => 'web'])->assertStatus(201);
        $this->assertNotEmpty($r->json('accessToken'));
        $this->assertArrayNotHasKey('refreshToken', $r->json());
        $sc = $this->setCookie($r);
        $this->assertNotNull($sc);
        $this->assertMatchesRegularExpression('/;\s*httponly/i', $sc);
        $this->assertMatchesRegularExpression('/;\s*secure/i', $sc);
        $this->assertMatchesRegularExpression('/;\s*samesite=strict/i', $sc);
        $this->assertMatchesRegularExpression('#;\s*path=/api/v1/auth(;|$)#i', $sc);
        $this->assertMatchesRegularExpression('/;\s*Max-Age=604800/i', $sc);
    }

    public function test_mobile_login_keeps_refresh_token_in_body_and_sets_no_cookie(): void
    {
        $r = $this->login('EMP001');
        $this->assertNotEmpty($r->json('refreshToken'));
        $this->assertNull($this->setCookie($r));
    }

    public function test_cookie_secure_false_drops_secure_flag(): void
    {
        config(['auth.eitf.cookie_secure' => 'false']);
        $sc = $this->setCookie($this->login('EMP001', self::PASSWORD, [], ['X-Client' => 'web']));
        $this->assertDoesNotMatchRegularExpression('/;\s*secure/i', $sc);
        $this->assertMatchesRegularExpression('/httponly/i', $sc);
    }

    public function test_cookie_refresh_with_csrf_rotates_and_old_cookie_is_single_use(): void
    {
        $rt = $this->cookieValue($this->login('EMP001', self::PASSWORD, [], ['X-Client' => 'web']));
        $r = $this->postWithCookie('/api/v1/auth/refresh', $rt, ['X-CSRF' => '1', 'X-Client' => 'web'])->assertStatus(201);
        $this->assertNotEmpty($r->json('accessToken'));
        $this->assertArrayNotHasKey('refreshToken', $r->json());
        $rotated = $this->cookieValue($r);
        $this->assertNotNull($rotated);
        $this->assertNotSame($rt, $rotated);
        $this->assertNotNull(DB::table('refresh_tokens')->where('token_hash', hash('sha256', $rt))->value('revoked_at'));

        // Replay fails and clears the cookie.
        $replay = $this->postWithCookie('/api/v1/auth/refresh', $rt, ['X-CSRF' => '1']);
        $this->assertApiError($replay, 401, '/^Invalid refresh token$/');
        $cleared = $this->setCookie($replay);
        $this->assertNotNull($cleared);
        $this->assertMatchesRegularExpression('/Max-Age=0/i', $cleared);
    }

    public function test_cookie_refresh_without_csrf_is_403_and_token_not_consumed(): void
    {
        $rt = $this->cookieValue($this->login('EMP001', self::PASSWORD, [], ['X-Client' => 'web']));
        $this->assertApiError($this->postWithCookie('/api/v1/auth/refresh', $rt), 403, '/^Missing X-CSRF header\.$/', 'CSRF_HEADER_REQUIRED');
        $this->assertNull(DB::table('refresh_tokens')->where('token_hash', hash('sha256', $rt))->value('revoked_at'));
        $this->postWithCookie('/api/v1/auth/refresh', $rt, ['X-CSRF' => '0'])->assertStatus(403);
    }

    public function test_mobile_refresh_with_body_token_rotates_without_csrf(): void
    {
        $rt = $this->login('EMP001')->json('refreshToken');
        $r = $this->postJson('/api/v1/auth/refresh', ['refreshToken' => $rt])->assertStatus(201);
        $this->assertNotEmpty($r->json('refreshToken'));
        $this->assertNotSame($rt, $r->json('refreshToken'));
        $this->assertNull($this->setCookie($r));
        $this->assertApiError($this->postJson('/api/v1/auth/refresh', ['refreshToken' => $rt]), 401, '/^Invalid refresh token$/');
        // Silent refresh is not a login: one LOGIN audit only.
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'LOGIN')->where('company_id', $this->co->id)->count());
    }

    public function test_refresh_without_any_token_is_401_and_expired_or_inactive_is_401(): void
    {
        $this->assertApiError($this->postJson('/api/v1/auth/refresh', [], ['X-CSRF' => '1']), 401, '/^Missing refresh token$/');

        $rt = $this->login('EMP001')->json('refreshToken');
        DB::table('refresh_tokens')->where('token_hash', hash('sha256', $rt))->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/api/v1/auth/refresh', ['refreshToken' => $rt])->assertStatus(401);

        $rt2 = $this->login('EMP001')->json('refreshToken');
        DB::table('users')->where('login_id', 'EMP001')->update(['status' => 'INACTIVE']);
        $this->assertApiError($this->postJson('/api/v1/auth/refresh', ['refreshToken' => $rt2]), 401, '/^Invalid refresh token$/');
    }

    public function test_logout_via_cookie_requires_csrf_revokes_and_clears(): void
    {
        $login = $this->login('EMP001', self::PASSWORD, [], ['X-Client' => 'web']);
        $rt = $this->cookieValue($login);
        $auth = $this->bearer($login->json('accessToken'));

        $this->postWithCookie('/api/v1/auth/logout', $rt, $auth)->assertStatus(403)->assertJsonPath('code', 'CSRF_HEADER_REQUIRED');
        $this->assertNull(DB::table('refresh_tokens')->where('token_hash', hash('sha256', $rt))->value('revoked_at'));

        $r = $this->postWithCookie('/api/v1/auth/logout', $rt, $auth + ['X-CSRF' => '1'])->assertStatus(201)->assertExactJson(['message' => 'Logged out']);
        $this->assertNotNull(DB::table('refresh_tokens')->where('token_hash', hash('sha256', $rt))->value('revoked_at'));
        $cleared = $this->setCookie($r);
        $this->assertMatchesRegularExpression('#path=/api/v1/auth#i', $cleared);
        $this->assertMatchesRegularExpression('/Max-Age=0/i', $cleared);
        $this->assertSame(0, DB::table('login_sessions')->where('company_id', $this->co->id)->where('is_online', true)->count());
        $this->assertTrue(DB::table('audit_logs')->where('company_id', $this->co->id)->where('action', 'LOGOUT')->exists());
    }

    public function test_mobile_logout_without_token_revokes_all_and_requires_bearer(): void
    {
        $a = $this->login('EMP001');
        $this->login('EMP001');
        $this->assertApiError($this->postJson('/api/v1/auth/logout'), 401, '/^Unauthorized$/');
        $this->postJson('/api/v1/auth/logout', [], $this->bearer($a->json('accessToken')))->assertStatus(201);
        $uid = DB::table('users')->where('login_id', 'EMP001')->value('id');
        $this->assertSame(0, DB::table('refresh_tokens')->where('user_id', $uid)->whereNull('revoked_at')->count());
    }
}
