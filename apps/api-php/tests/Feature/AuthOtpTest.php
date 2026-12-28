<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use App\Services\Otp\OtpService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\Fixtures;

/** Port of apps/api/test/otp-login.e2e.mjs (OTP sections) and otp-dev-echo.spec.ts. */
class AuthOtpTest extends AuthTestCase
{
    private Employee $emp;

    private User $acct;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.eitf.smtp_host' => 'smtp.example.test', 'auth.eitf.smtp_from_email' => 'hrms@example.test']);
        [$this->emp, $this->acct] = $this->employeeAccount('9876500011', 'asha@example.test');
    }

    /** @return array{0: Employee, 1: User} */
    private function employeeAccount(string $mobile, ?string $email, array $empAttrs = [], array $userAttrs = [], string $role = 'EMPLOYEE'): array
    {
        $emp = Fixtures::employee($this->co, array_merge(['mobile' => $mobile, 'email' => $email, 'status' => 'ACTIVE'], $empAttrs));

        return [$emp, $this->user($role, $emp, $userAttrs)];
    }

    private function requestOtp(string $mobile, array $server = []): TestResponse
    {
        return $this->withServerVariables($server + ['REMOTE_ADDR' => '198.51.100.20'])
            ->postJson('/api/v1/auth/otp/request', ['mobile' => $mobile, 'companyId' => $this->co->id]);
    }

    private function verifyOtp(string $mobile, string $code, array $extra = [], array $headers = []): TestResponse
    {
        return $this->postJson('/api/v1/auth/otp/verify', array_merge(['mobile' => $mobile, 'code' => $code, 'companyId' => $this->co->id], $extra), $headers);
    }

    private function lastCode(): string
    {
        $this->assertNotEmpty($this->sentMail, 'an OTP email was sent');
        preg_match('/^\s{4}(\d{6})$/m', end($this->sentMail)['text'], $m);

        return $m[1];
    }

    /** Moves the cooldown out of the way (older challenges look 31 s old). */
    private function ageChallenges(int $seconds = 31): void
    {
        DB::statement("UPDATE otp_challenges SET created_at = created_at - interval '{$seconds} seconds' WHERE company_id = ?", [$this->co->id]);
    }

    public function test_status_reports_policy(): void
    {
        $this->getJson('/api/v1/auth/otp/status')->assertOk()->assertExactJson([
            'enabled' => true, 'channel' => 'email', 'codeLength' => 6, 'expiresInSeconds' => 300, 'resendAfterSeconds' => 30,
        ]);
    }

    public function test_disabled_without_delivery_channel(): void
    {
        config(['auth.eitf.smtp_host' => null]);
        $r = $this->getJson('/api/v1/auth/otp/status')->assertOk();
        $r->assertJsonPath('enabled', false)->assertJsonPath('channel', null);
        $this->assertMatchesRegularExpression('/not configured/', $r->json('configurationError'));
        $this->assertApiError($this->requestOtp('9876500011'), 503, '/^Mobile OTP login is not configured/');
        $this->assertApiError($this->verifyOtp('9876500011', '123456'), 503);
    }

    public function test_request_emails_code_never_returns_it_and_stores_only_hmac(): void
    {
        $r = $this->requestOtp('+91 98765 00011')->assertStatus(201);
        $r->assertExactJson([
            'message' => OtpService::SENT_MESSAGE, 'channel' => 'email', 'expiresInSeconds' => 300, 'resendAfterSeconds' => 30,
        ]);
        $code = $this->lastCode();
        $this->assertStringNotContainsString($code, $r->getContent());
        $this->assertSame('asha@example.test', $this->sentMail[0]['to']);
        $this->assertSame('otp', $this->sentMail[0]['category']);

        $ch = DB::table('otp_challenges')->where('company_id', $this->co->id)->first();
        $this->assertSame('9876500011', $ch->mobile);
        $this->assertSame($this->acct->id, $ch->user_id);
        $this->assertSame('sent', $ch->sms_status);
        $this->assertSame('198.51.100.20', $ch->request_ip);
        $this->assertNotSame($code, $ch->code_hash);
        $this->assertSame(hash_hmac('sha256', "{$ch->id}:{$code}", 'test-otp-hash-secret-at-least-32-characters-long'), $ch->code_hash);
    }

    public function test_wrong_then_correct_code_logs_in_once(): void
    {
        $this->requestOtp('9876500011');
        $code = $this->lastCode();
        $bad = $code === '000000' ? '111111' : '000000';
        $this->assertApiError($this->verifyOtp('9876500011', $bad), 401, '/^Incorrect OTP\. 4 attempts remaining\.$/');

        $r = $this->verifyOtp('9876500011', $code, [], ['X-Client' => 'web'])->assertStatus(201);
        $r->assertJsonPath('user.id', $this->acct->id)->assertJsonPath('user.roles', ['EMPLOYEE']);
        $this->assertArrayNotHasKey('refreshToken', $r->json());
        $this->assertTrue(DB::table('audit_logs')->where('actor_id', $this->acct->id)->where('action', 'LOGIN')
            ->whereRaw("metadata->>'method' = 'mobile_otp'")->exists());
        $this->assertTrue(DB::table('audit_logs')->where('actor_id', $this->acct->id)->where('action', 'LOGIN_FAILED')
            ->whereRaw("metadata->>'reason' = 'mismatch'")->exists());

        // Single use.
        $this->assertApiError($this->verifyOtp('9876500011', $code), 401, '/^No active OTP for this number/');
    }

    public function test_expired_code(): void
    {
        $this->requestOtp('9876500011');
        $code = $this->lastCode();
        DB::table('otp_challenges')->where('company_id', $this->co->id)->update(['expires_at' => now()->subSecond()]);
        $this->assertApiError($this->verifyOtp('9876500011', $code), 401, '/^This OTP has expired\. Please request a new OTP\.$/');
    }

    public function test_invalid_input_and_unregistered_number(): void
    {
        $this->assertApiError($this->verifyOtp('9876500011', 'abcd'), 401, '/^Invalid or expired OTP\.$/');
        $this->assertApiError($this->requestOtp('5876500011'), 400, '/^Enter a valid 10-digit Indian mobile number\.$/');
        $this->assertApiError($this->postJson('/api/v1/auth/otp/request', ['mobile' => '123']), 400, '/^mobile must be longer than or equal to 10 characters$/');

        // Unregistered: same response, no email, challenge without user, same incorrect wording.
        $r = $this->requestOtp('9000000001')->assertStatus(201);
        $this->assertSame(OtpService::SENT_MESSAGE, $r->json('message'));
        $this->assertEmpty($this->sentMail);
        $ch = DB::table('otp_challenges')->where('mobile', '9000000001')->first();
        $this->assertNull($ch->user_id);
        $this->assertSame('not_sent', $ch->sms_status);
        $this->assertApiError($this->verifyOtp('9000000001', '123456'), 401, '/^Incorrect OTP\. 4 attempts remaining\.$/');
    }

    public function test_new_otp_replaces_previous(): void
    {
        $this->requestOtp('9876500011');
        $first = $this->lastCode();
        $this->ageChallenges();
        $this->requestOtp('9876500011')->assertStatus(201);
        $second = $this->lastCode();
        if ($first !== $second) {
            $this->verifyOtp('9876500011', $first)->assertStatus(401);
        }
        $this->ageChallenges(0);
        $this->requestOtp('9876500011')->assertStatus(429);
        $this->assertSame(1, DB::table('otp_challenges')->where('company_id', $this->co->id)->whereNull('consumed_at')->count());
    }

    public function test_five_wrong_attempts_kill_the_challenge(): void
    {
        $this->requestOtp('9876500011');
        $code = $this->lastCode();
        $bad = $code === '000000' ? '111111' : '000000';
        for ($i = 4; $i >= 1; $i--) {
            $this->assertApiError($this->verifyOtp('9876500011', $bad), 401, "/{$i} attempts? remaining/");
        }
        $this->assertApiError($this->verifyOtp('9876500011', $bad), 401, '/^Too many incorrect attempts\. Please request a new OTP\.$/');
        $this->verifyOtp('9876500011', $code)->assertStatus(401);
    }

    public function test_cooldown_and_per_mobile_and_per_ip_limits(): void
    {
        $this->requestOtp('9876500011')->assertStatus(201);
        $this->assertApiError($this->requestOtp('9876500011'), 429, '/^Please wait (30|29) seconds before requesting a new OTP\.$/');
        // Same for unregistered numbers.
        $this->requestOtp('9000000002')->assertStatus(201);
        $this->assertApiError($this->requestOtp('9000000002'), 429, '/^Please wait/');

        // 5 per hour per mobile.
        for ($i = 0; $i < 4; $i++) {
            $this->ageChallenges();
            $this->requestOtp('9876500011')->assertStatus(201);
        }
        $this->ageChallenges();
        $this->assertApiError($this->requestOtp('9876500011'), 429, '/^Too many OTP requests for this number\. Try again later\.$/');

        // Per IP per hour.
        config(['auth.eitf.otp_max_per_ip_per_hour' => 3]);
        $this->assertApiError($this->requestOtp('9000000003'), 429, '/^Too many OTP requests from this network\. Try again later\.$/');
        $this->requestOtp('9000000003', ['REMOTE_ADDR' => '198.51.100.99'])->assertStatus(201);
    }

    public function test_ineligible_accounts_get_no_otp(): void
    {
        $cases = [
            'HR account' => $this->employeeAccount('9876500021', 'a1@example.test', [], [], 'HR'),
            'inactive user' => $this->employeeAccount('9876500022', 'a2@example.test', [], ['status' => 'INACTIVE']),
            'resigned employee' => $this->employeeAccount('9876500023', 'a3@example.test', ['status' => 'RESIGNED']),
            'no email' => $this->employeeAccount('9876500024', null),
            'locked just now' => $this->employeeAccount('9876500025', 'a5@example.test', [], ['status' => 'LOCKED', 'locked_at' => now()]),
        ];
        foreach ($cases as $name => [$emp]) {
            $this->requestOtp($emp->mobile)->assertStatus(201)->assertJsonPath('message', OtpService::SENT_MESSAGE);
            $this->assertEmpty($this->sentMail, $name);
            $this->assertNull(DB::table('otp_challenges')->where('mobile', $emp->mobile)->value('user_id'), $name);
        }
    }

    public function test_expired_timed_lockout_logs_in_and_unlocks(): void
    {
        [, $u] = $this->employeeAccount('9876500031', 'b1@example.test', [], ['status' => 'LOCKED', 'locked_at' => now()->subMinutes(31), 'failed_login_attempts' => 5]);
        $this->requestOtp('9876500031');
        $this->verifyOtp('9876500031', $this->lastCode())->assertStatus(201);
        $this->assertSame('ACTIVE', $this->userRow($u->id)->status);
    }

    public function test_employee_record_mobile_is_authoritative_and_formats_match(): void
    {
        // Old number left on the login account stops working once HR changes the employee mobile.
        [, $u] = $this->employeeAccount('+91 98765-00041', 'c1@example.test', [], ['mobile' => '9876500042']);
        $this->requestOtp('9876500042');
        $this->assertEmpty($this->sentMail);
        $this->requestOtp('9876500041');
        $this->verifyOtp('9876500041', $this->lastCode())->assertStatus(201)->assertJsonPath('user.id', $u->id);
    }

    public function test_deactivated_after_request_cannot_log_in(): void
    {
        $this->requestOtp('9876500011');
        $code = $this->lastCode();
        DB::table('employees')->where('id', $this->emp->id)->update(['is_active' => false]);
        $this->assertApiError($this->verifyOtp('9876500011', $code), 401, '/^Invalid or expired OTP\.$/');
    }

    public function test_sms_channel_takes_precedence(): void
    {
        config([
            'auth.eitf.sms_gateway_url' => 'http://sms.example.test/http-tokenkeyapi.php',
            'auth.eitf.sms_auth_key' => 'k', 'auth.eitf.sms_sender_id' => 'MAXITE', 'auth.eitf.sms_template_id' => '127',
        ]);
        Http::fake(['sms.example.test/*' => Http::response('Message Submitted 12345', 200)]);
        $r = $this->requestOtp('9876500011')->assertStatus(201);
        $r->assertJsonPath('channel', 'sms')->assertJsonPath('message', OtpService::SENT_SMS_MESSAGE);
        $this->assertEmpty($this->sentMail);
        $code = null;
        Http::assertSent(function ($req) use (&$code) {
            parse_str(parse_url($req->url(), PHP_URL_QUERY), $q);
            preg_match('/is (\d{6})\./', $q['message'], $m);
            $code = $m[1] ?? null;

            return $q['number'] === '919876500011';
        });
        $this->assertSame('Message Submitted 12345', DB::table('otp_challenges')->where('mobile', '9876500011')->value('provider_message_id'));
        $this->verifyOtp('9876500011', $code)->assertStatus(201);
    }

    public function test_otp_login_with_totp(): void
    {
        $secret = \App\Services\Auth\Totp::generateSecret();
        DB::table('users')->where('id', $this->acct->id)->update(['totp_enabled' => true, 'totp_secret' => $secret]);
        $this->requestOtp('9876500011');
        $this->assertApiError($this->verifyOtp('9876500011', $this->lastCode()), 401, '/^Invalid 2FA code$/');
        $this->ageChallenges();
        $this->requestOtp('9876500011');
        $this->verifyOtp('9876500011', $this->lastCode(), ['totpCode' => \App\Services\Auth\Totp::generate($secret)])->assertStatus(201);
    }

    public function test_purge_command_deletes_rows_older_than_7_days(): void
    {
        $this->requestOtp('9876500011');
        $this->requestOtp('9000000005');
        DB::table('otp_challenges')->where('mobile', '9000000005')->update(['created_at' => now()->subDays(8)]);
        $this->artisan('otp:purge')->assertExitCode(0);
        $this->assertSame(['9876500011'], DB::table('otp_challenges')->where('company_id', $this->co->id)->pluck('mobile')->all());
    }
}
