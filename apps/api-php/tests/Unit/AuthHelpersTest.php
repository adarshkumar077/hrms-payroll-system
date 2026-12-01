<?php

namespace Tests\Unit;

use App\Exceptions\ApiException;
use App\Services\Auth\FailedLoginLimiter;
use App\Services\Auth\SecurityPolicy;
use App\Services\Auth\Totp;
use App\Services\Auth\UserAgent;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Tests\TestCase;

/** Ports of totp.spec.ts, failed-login-limiter.spec.ts, ip-allowlist.guard.spec.ts, ua.util. */
class AuthHelpersTest extends TestCase
{
    public function test_totp_rfc6238_compatible_with_otplib(): void
    {
        $secret = Totp::generateSecret();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        $token = Totp::generate($secret);
        $this->assertTrue(Totp::verify($token, $secret));
        $this->assertFalse(Totp::verify($token === '000000' ? '111111' : '000000', $secret));
        $this->assertFalse(Totp::verify('', $secret));
        // RFC 6238 appendix B vector (SHA-1, T=59 → 94287082, 6-digit = 287082).
        $rfcSecret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // base32("12345678901234567890")
        $this->assertSame('287082', Totp::generate($rfcSecret, 59));
        $this->assertSame('081804', Totp::generate($rfcSecret, 1111111109));
        $this->assertMatchesRegularExpression('#^otpauth://totp/#', Totp::uri('a@b.c', $secret));
    }

    public function test_failed_login_limiter(): void
    {
        $t = 1_000_000;
        $l = new FailedLoginLimiter(3, 60_000, function () use (&$t) {
            return $t;
        }, new Repository(new ArrayStore));
        for ($i = 0; $i < 3; $i++) {
            $l->assertAllowed('1.1.1.1');
            $l->recordFailure('1.1.1.1');
        }
        try {
            $l->assertAllowed('1.1.1.1');
            $this->fail('expected 429');
        } catch (ApiException $e) {
            $this->assertSame(429, $e->getStatusCode());
        }
        $l->assertAllowed('2.2.2.2');
        $t += 61_000;
        $l->assertAllowed('1.1.1.1');

        $busy = new FailedLoginLimiter(3, 600_000, null, new Repository(new ArrayStore));
        for ($i = 0; $i < 500; $i++) {
            $busy->assertAllowed('9.9.9.9');
        }
        $this->assertSame(10, (new FailedLoginLimiter)->limit, 'AUTH_FAILED_LOGIN_LIMIT default');
    }

    public function test_ip_allowlist_matching(): void
    {
        SecurityPolicy::assertIpAllowed('198.51.100.9', []);
        SecurityPolicy::assertIpAllowed('203.0.113.5', ['203.0.113.5']);
        SecurityPolicy::assertIpAllowed('::ffff:203.0.113.5', ['203.0.113.5']);
        SecurityPolicy::assertIpAllowed('10.0.0.7', ['10.0.*']);
        SecurityPolicy::assertIpAllowed('127.0.0.1', ['203.0.113.5']);
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('IP 198.51.100.9 is not on the allow-list');
        SecurityPolicy::assertIpAllowed('198.51.100.9', ['203.0.113.5']);
    }

    public function test_user_agent_parsing(): void
    {
        $this->assertSame(['device' => 'Unknown', 'browser' => 'Unknown'], UserAgent::parse(null));
        $this->assertSame(['device' => 'Mobile', 'browser' => 'Chrome'], UserAgent::parse('Mozilla/5.0 (Linux; Android 14) Chrome/120 Mobile'));
        $this->assertSame(['device' => 'Desktop', 'browser' => 'Edge'], UserAgent::parse('Mozilla/5.0 (Windows NT 10.0) Chrome/120 Edg/120'));
        $this->assertSame(['device' => 'Tablet', 'browser' => 'Safari'], UserAgent::parse('Mozilla/5.0 (iPad) Safari/604'));
    }
}
