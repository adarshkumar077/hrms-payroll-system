<?php

namespace Tests\Unit;

use App\Services\Mail\MailService;
use App\Services\Mail\OtpEmailTemplate;
use Tests\TestCase;

/** Port of apps/api/src/mail/mail.service.spec.ts (OTP sending path) + the OTP email template. */
class OtpMailTest extends TestCase
{
    private function mail(callable $behaviour, array &$calls, array $cfg = ['smtp_host' => 'smtp.example.com', 'smtp_from_email' => 'hrms@example.com', 'smtp_from_name' => 'EITF HRMS']): MailService
    {
        foreach (['smtp_host', 'smtp_from_email', 'smtp_from_name', 'mail_max_per_minute'] as $k) {
            config(["auth.eitf.$k" => $cfg[$k] ?? null]);
        }

        return new MailService(function (array $m) use ($behaviour, &$calls) {
            $calls[] = $m;

            return $behaviour(count($calls));
        }, fn () => null, true);
    }

    public function test_configured_only_with_host_and_valid_from(): void
    {
        foreach ([[[], false], [['smtp_host' => 'h'], false], [['smtp_from_email' => 'a@b.co'], false], [['smtp_host' => 'h', 'smtp_from_email' => 'a@b.co'], true]] as [$cfg, $want]) {
            config(['auth.eitf.smtp_host' => $cfg['smtp_host'] ?? null, 'auth.eitf.smtp_from_email' => $cfg['smtp_from_email'] ?? null]);
            $this->assertSame($want, (new MailService)->isConfigured());
        }
    }

    public function test_sends_and_from_header(): void
    {
        $calls = [];
        $mail = $this->mail(fn () => '<m1@x>', $calls);
        $this->assertSame(['ok' => true, 'messageId' => '<m1@x>', 'attempts' => 1], $mail->send(['to' => 'emp@example.com', 'subject' => 'S', 'text' => 'T', 'category' => 'test']));
        $this->assertSame(['name' => 'EITF HRMS', 'address' => 'hrms@example.com'], $mail->fromHeader());
    }

    public function test_retries_transient_failures_then_succeeds(): void
    {
        $calls = [];
        $mail = $this->mail(function ($n) {
            if ($n < 3) {
                throw new \RuntimeException('conn', 0);
            }

            return 'ok';
        }, $calls);
        $r = $mail->send(['to' => 'a@b.co', 'subject' => 's', 'text' => 't', 'category' => 'otp']);
        $this->assertTrue($r['ok']);
        $this->assertSame(3, $r['attempts']);
    }

    public function test_permanent_failures_are_not_retried(): void
    {
        $calls = [];
        $mail = $this->mail(fn () => throw new \RuntimeException('auth', 535), $calls);
        $r = $mail->send(['to' => 'a@b.co', 'subject' => 's', 'text' => 't', 'category' => 'otp']);
        $this->assertFalse($r['ok']);
        $this->assertSame(1, $r['attempts']);
        $this->assertCount(1, $calls);
        $this->assertMatchesRegularExpression('/EAUTH/', $r['error']);
    }

    public function test_gives_up_after_three_transient_failures(): void
    {
        $calls = [];
        $r = $this->mail(fn () => throw new \RuntimeException('t'), $calls)->send(['to' => 'a@b.co', 'subject' => 's', 'text' => 't', 'category' => 'otp']);
        $this->assertSame([false, 3, 3], [$r['ok'], $r['attempts'], count($calls)]);
    }

    public function test_invalid_recipient_and_per_minute_cap(): void
    {
        $calls = [];
        $mail = $this->mail(fn () => 'x', $calls, ['smtp_host' => 'h', 'smtp_from_email' => 'a@b.co', 'mail_max_per_minute' => '2']);
        $this->assertSame('invalid_recipient', $mail->send(['to' => 'not-an-email', 'subject' => 's', 'text' => 't', 'category' => 'x'])['error']);
        $mail->send(['to' => 'a@b.co', 'subject' => 's', 'text' => 't', 'category' => 'x']);
        $mail->send(['to' => 'a@b.co', 'subject' => 's', 'text' => 't', 'category' => 'x']);
        $this->assertSame('rate_limited', $mail->send(['to' => 'a@b.co', 'subject' => 's', 'text' => 't', 'category' => 'x'])['error']);
    }

    public function test_without_smtp_nothing_is_sent(): void
    {
        config(['auth.eitf.smtp_host' => null]);
        $this->assertSame(['ok' => false, 'error' => 'smtp_not_configured', 'attempts' => 0],
            (new MailService)->send(['to' => 'a@b.co', 'subject' => 's', 'text' => 't', 'category' => 'x']));
    }

    public function test_helpers(): void
    {
        $this->assertSame('r***@example.test', MailService::maskEmail('ravi.kumar@example.test'));
        $this->assertSame('***', MailService::maskEmail(null));
        $this->assertTrue(MailService::isDeliverableEmail('a.b@company.co.in'));
        foreach (['', 'a@b', 'a b@c.com', 'a@b.c', '<x>@y.com', null] as $bad) {
            $this->assertFalse(MailService::isDeliverableEmail($bad));
        }
    }

    public function test_otp_email_template(): void
    {
        $t = OtpEmailTemplate::build('482913', 5, '<b>Asha</b>', 'hr@example.test');
        foreach (['482913', '5 minutes', 'never share', 'hr@example.test', 'Enhancing IT Infrastructure'] as $part) {
            $this->assertStringContainsString($part, $t['html']);
            $this->assertStringContainsString(strtolower($part), strtolower($t['text']));
        }
        $this->assertStringNotContainsString('<b>Asha</b>', $t['html']);
        $this->assertStringContainsString('&lt;b&gt;Asha&lt;/b&gt;', $t['html']);
        $this->assertSame('Your EITF HRMS login code: 482913', $t['subject']);
    }
}
