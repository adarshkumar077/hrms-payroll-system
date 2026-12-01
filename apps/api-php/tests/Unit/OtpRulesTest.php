<?php

namespace Tests\Unit;

use App\Services\Mail\MailService;
use App\Services\Otp\Mobile;
use App\Services\Otp\OtpService;
use App\Services\Sms\SmsService;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** Ports of mobile.util.spec.ts and the isOtpEligible / hashing parts of otp-dev-echo.spec.ts. */
class OtpRulesTest extends TestCase
{
    public function test_normalize_indian_mobile(): void
    {
        foreach (['9876543210', '+919876543210', '919876543210', '09876543210', '+91 98765-43210', ' 98765 43210 '] as $in) {
            $this->assertSame('9876543210', Mobile::normalizeIndian($in), $in);
        }
        foreach (['', '12345', '5876543210', '98765432100', '+1 9876543210', '98765abcde', null, 9876543210] as $in) {
            $this->assertNull(Mobile::normalizeIndian($in), var_export($in, true));
        }
        $this->assertSame('******3210', Mobile::mask('9876543210'));
        $this->assertSame('******', Mobile::mask(null));
    }

    private function base(array $over = []): array
    {
        return array_merge(['status' => 'ACTIVE', 'employeeId' => 'e1', 'employee' => ['isActive' => true], 'roles' => ['EMPLOYEE']], $over);
    }

    public function test_eligibility(): void
    {
        $this->assertTrue(OtpService::isEligible($this->base()));
        $this->assertTrue(OtpService::isEligible($this->base(['status' => 'PENDING_PASSWORD_CHANGE'])));
        foreach (['SUPER_ADMIN', 'ADMIN', 'HR'] as $role) {
            $this->assertFalse(OtpService::isEligible($this->base(['roles' => [$role]])));
            $this->assertFalse(OtpService::isEligible($this->base(['roles' => ['EMPLOYEE', $role]])));
        }
        $this->assertFalse(OtpService::isEligible($this->base(['status' => 'INACTIVE'])));
        $this->assertFalse(OtpService::isEligible($this->base(['status' => 'LOCKED'])));
        $this->assertFalse(OtpService::isEligible($this->base(['employee' => ['isActive' => false]])));
        $this->assertFalse(OtpService::isEligible($this->base(['employeeId' => null, 'employee' => null])));
        $this->assertFalse(OtpService::isEligible(null));
        foreach (['RESIGNED', 'TERMINATED', 'INACTIVE'] as $s) {
            $this->assertFalse(OtpService::isEligible($this->base(['employee' => ['isActive' => true, 'status' => $s]])));
        }
        foreach (['PROBATION', 'NOTICE'] as $s) {
            $this->assertTrue(OtpService::isEligible($this->base(['employee' => ['isActive' => true, 'status' => $s]])));
        }
    }

    public function test_timed_lockout_eligibility(): void
    {
        $now = CarbonImmutable::parse('2026-11-26T10:00:00Z');
        $locked = $this->base(['status' => 'LOCKED']);
        $this->assertFalse(OtpService::isEligible($locked + ['lockedAt' => CarbonImmutable::parse('2026-11-26T09:50:00Z')], 30, $now));
        $this->assertTrue(OtpService::isEligible(['lockedAt' => CarbonImmutable::parse('2026-11-26T09:00:00Z')] + $locked, 30, $now));
        $this->assertFalse(OtpService::isEligible(['lockedAt' => null] + $locked, 30, $now));
        $this->assertFalse(OtpService::isEligible(['lockedAt' => CarbonImmutable::parse('2026-11-26T09:00:00Z')] + $locked));
    }

    public function test_hash_key_derivation_matches_node(): void
    {
        $otp = new OtpService(new MailService, new SmsService);
        // Dedicated secret (phpunit.xml OTP_HASH_SECRET): HMAC-SHA256(secret, "<id>:<code>").
        $this->assertSame(hash_hmac('sha256', 'abc:123456', 'test-otp-hash-secret-at-least-32-characters-long'), $otp->hashCode('abc', '123456'));
        // Fallback: key = HMAC-SHA256(JWT_ACCESS_SECRET, "eitf-otp-hash-key-v1") (raw bytes), as Node.
        config(['auth.eitf.otp_hash_secret' => 'short']);
        $key = hash_hmac('sha256', 'eitf-otp-hash-key-v1', 'test-access-secret-at-least-32-characters-long', true);
        $this->assertSame(hash_hmac('sha256', 'abc:123456', $key), $otp->hashCode('abc', '123456'));
    }

    public function test_incorrect_message_wording(): void
    {
        $this->assertSame('Incorrect OTP. 4 attempts remaining.', OtpService::incorrectMessage(4));
        $this->assertSame('Incorrect OTP. 1 attempt remaining.', OtpService::incorrectMessage(1));
        $this->assertSame('Incorrect OTP. Please request a new OTP.', OtpService::incorrectMessage(0));
    }
}
