import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { SmsService } from './sms.service';
import { OtpService } from '../auth/otp/otp.service';
import { MailService } from '../mail/mail.service';

const ENV: Record<string, string> = {
  SMS_GATEWAY_URL: 'http://sms.example.test/http-tokenkeyapi.php',
  SMS_AUTH_KEY: 'test-key-123',
  SMS_SENDER_ID: 'MAXITE',
  SMS_ROUTE: '1',
  SMS_TEMPLATE_ID: '1277178747382314628',
};
const cfg = (env: Record<string, string>) => ({ get: (k: string) => env[k] });

function fakeFetch(status: number, body: string) {
  const calls: string[] = [];
  const fn = async (url: string) => {
    calls.push(url);
    return { ok: status >= 200 && status < 300, status, text: async () => body };
  };
  return { fn, calls };
}

describe('SmsService', () => {
  test('not configured without key / sender / template', () => {
    assert.equal(SmsService.withFetch(cfg({}), fakeFetch(200, 'ok').fn).isConfigured(), false);
    const { SMS_AUTH_KEY, ...noKey } = ENV;
    assert.equal(SmsService.withFetch(cfg(noKey), fakeFetch(200, 'ok').fn).isConfigured(), false);
    assert.equal(SmsService.withFetch(cfg(ENV), fakeFetch(200, 'ok').fn).isConfigured(), true);
  });

  test('sends the DLT template with the code, 91-prefixed number and template id', async () => {
    const f = fakeFetch(200, 'Message Submitted 12345');
    const res = await SmsService.withFetch(cfg(ENV), f.fn).sendOtp('9876543210', '042517');
    assert.equal(res.ok, true);
    assert.equal(f.calls.length, 1);
    const u = new URL(f.calls[0]);
    assert.equal(u.searchParams.get('authentic-key'), 'test-key-123');
    assert.equal(u.searchParams.get('senderid'), 'MAXITE');
    assert.equal(u.searchParams.get('route'), '1');
    assert.equal(u.searchParams.get('number'), '919876543210');
    assert.equal(u.searchParams.get('templateid'), '1277178747382314628');
    const msg = u.searchParams.get('message')!;
    assert.match(msg, /^Your OTP for Maximatech is 042517\. /);
    assert.ok(!msg.includes('{#number#}'));
  });

  test('custom SMS_OTP_MESSAGE with \\n line breaks', () => {
    const svc = SmsService.withFetch(cfg({ ...ENV, SMS_OTP_MESSAGE: 'Code {#number#}\\nBye' }), fakeFetch(200, 'ok').fn);
    assert.equal(svc.otpMessage('111111'), 'Code 111111\nBye');
  });

  test('gateway error text with HTTP 200 is a failure (no retry)', async () => {
    const f = fakeFetch(200, 'Invalid Authentic Key');
    const res = await SmsService.withFetch(cfg(ENV), f.fn).sendOtp('9876543210', '123456');
    assert.equal(res.ok, false);
    assert.equal(f.calls.length, 1);
  });

  test('refuses invalid numbers without calling the gateway', async () => {
    const f = fakeFetch(200, 'ok');
    const res = await SmsService.withFetch(cfg(ENV), f.fn).sendOtp('12345', '123456');
    assert.equal(res.error, 'invalid_recipient');
    assert.equal(f.calls.length, 0);
  });
});

describe('OTP channel selection', () => {
  const base = { JWT_ACCESS_SECRET: 'x'.repeat(40) };
  const otpWith = (env: Record<string, string>) => {
    const config = cfg({ ...base, ...env }) as any;
    return new OtpService({} as any, config, new MailService(config), {} as any, SmsService.withFetch(config, fakeFetch(200, 'ok').fn));
  };

  test('SMS gateway configured → channel sms, enabled without SMTP', () => {
    const otp = otpWith(ENV);
    assert.equal(otp.isEnabled(), true);
    assert.equal(otp.status().channel, 'sms');
  });

  test('neither configured → disabled', () => {
    const otp = otpWith({});
    assert.equal(otp.isEnabled(), false);
    assert.equal(otp.status().channel, null);
  });

  test('OTP_TTL_MINUTES is clamped to 2–10 minutes', () => {
    assert.equal(otpWith({ ...ENV }).ttlSeconds(), 300);
    assert.equal(otpWith({ ...ENV, OTP_TTL_MINUTES: '10' }).ttlSeconds(), 600);
    assert.equal(otpWith({ ...ENV, OTP_TTL_MINUTES: '60' }).ttlSeconds(), 600);
    assert.equal(otpWith({ ...ENV, OTP_TTL_MINUTES: '1' }).ttlSeconds(), 120);
  });
});
