<?php

namespace Tests\Unit;

use App\Services\Mail\MailService;
use App\Services\Otp\OtpService;
use App\Services\Sms\SmsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Port of apps/api/src/sms/sms.service.spec.ts (SMS via Http::fake). */
class SmsServiceTest extends TestCase
{
    private const ENV = [
        'sms_gateway_url' => 'http://sms.example.test/http-tokenkeyapi.php',
        'sms_auth_key' => 'test-key-123',
        'sms_sender_id' => 'MAXITE',
        'sms_route' => '1',
        'sms_template_id' => '1277178747382314628',
    ];

    private function env(array $env): void
    {
        foreach (['sms_gateway_url', 'sms_auth_key', 'sms_sender_id', 'sms_route', 'sms_template_id', 'sms_otp_message', 'smtp_host', 'smtp_from_email', 'otp_ttl_minutes'] as $k) {
            config(["auth.eitf.$k" => $env[$k] ?? null]);
        }
    }

    private function sms(): SmsService
    {
        return new SmsService(fn () => null);
    }

    public function test_not_configured_without_key_sender_template(): void
    {
        $this->env([]);
        $this->assertFalse($this->sms()->isConfigured());
        $noKey = self::ENV;
        unset($noKey['sms_auth_key']);
        $this->env($noKey);
        $this->assertFalse($this->sms()->isConfigured());
        $this->env(self::ENV);
        $this->assertTrue($this->sms()->isConfigured());
    }

    public function test_sends_dlt_template_with_code_number_and_template_id(): void
    {
        $this->env(self::ENV);
        Http::fake(['*' => Http::response('Message Submitted 12345', 200)]);
        $res = $this->sms()->sendOtp('9876543210', '042517');
        $this->assertSame(['ok' => true, 'messageId' => 'Message Submitted 12345'], $res);
        Http::assertSentCount(1);
        Http::assertSent(function ($req) {
            $this->assertStringStartsWith('http://sms.example.test/http-tokenkeyapi.php?', $req->url());
            parse_str(parse_url($req->url(), PHP_URL_QUERY), $q);
            $this->assertSame('test-key-123', $q['authentic-key']);
            $this->assertSame('MAXITE', $q['senderid']);
            $this->assertSame('1', $q['route']);
            $this->assertSame('919876543210', $q['number']);
            $this->assertSame('1277178747382314628', $q['templateid']);
            $this->assertMatchesRegularExpression('/^Your OTP for Maximatech is 042517\. /', $q['message']);
            $this->assertStringNotContainsString('{#number#}', $q['message']);
            $this->assertStringContainsString("\nRegards,Maximatech\nTroishub", $q['message']);

            return true;
        });
    }

    public function test_custom_message_with_escaped_newlines(): void
    {
        $this->env(self::ENV + ['sms_otp_message' => 'Code {#number#}\nBye']);
        $this->assertSame("Code 111111\nBye", $this->sms()->otpMessage('111111'));
    }

    public function test_gateway_error_text_with_http_200_is_failure_without_retry(): void
    {
        $this->env(self::ENV);
        Http::fake(['*' => Http::response('Invalid Authentic Key', 200)]);
        $res = $this->sms()->sendOtp('9876543210', '123456');
        $this->assertFalse($res['ok']);
        $this->assertSame('http_200:Invalid Authentic Key', $res['error']);
        Http::assertSentCount(1);
    }

    public function test_http_error_and_network_error_are_retried_once(): void
    {
        $this->env(self::ENV);
        Http::fake(['*' => Http::sequence()->push('down', 503)->push('OK 1', 200)]);
        $this->assertTrue($this->sms()->sendOtp('9876543210', '123456')['ok']);
        Http::assertSentCount(2);
    }

    public function test_timeout_is_reported_after_retry(): void
    {
        $this->env(self::ENV);
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));
        $this->assertSame(['ok' => false, 'error' => 'timeout'], $this->sms()->sendOtp('9876543210', '123456'));
    }

    public function test_refuses_invalid_numbers_without_calling_gateway(): void
    {
        $this->env(self::ENV);
        Http::fake();
        $this->assertSame('invalid_recipient', $this->sms()->sendOtp('12345', '123456')['error']);
        Http::assertNothingSent();
    }

    public function test_channel_selection_and_ttl_clamp(): void
    {
        $otp = fn () => new OtpService(new MailService, $this->sms());
        $this->env(self::ENV);
        $this->assertTrue($otp()->isEnabled());
        $this->assertSame('sms', $otp()->status()['channel']);

        $this->env([]);
        $this->assertFalse($otp()->isEnabled());
        $this->assertNull($otp()->status()['channel']);

        $this->env(['smtp_host' => 'smtp.example.com', 'smtp_from_email' => 'hrms@example.com']);
        $this->assertSame('email', $otp()->status()['channel']);

        foreach ([[null, 300], ['10', 600], ['60', 600], ['1', 120], ['abc', 300], ['2.5', 150]] as [$v, $want]) {
            $this->env(self::ENV + ['otp_ttl_minutes' => $v]);
            $this->assertSame($want, $otp()->ttlSeconds(), "OTP_TTL_MINUTES={$v}");
        }
    }
}
