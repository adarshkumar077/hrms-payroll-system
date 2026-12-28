import { Injectable, Logger } from '@nestjs/common';
import { ConfigService } from '@nestjs/config';
import { maskMobile } from '../auth/otp/mobile.util';

export type SmsResult = { ok: boolean; messageId?: string; error?: string };

type ConfigLike = { get<T = string>(key: string): T | undefined };
type FetchLike = (url: string, init?: { signal?: AbortSignal }) => Promise<{ ok: boolean; status: number; text(): Promise<string> }>;

/** DLT variable placeholder in the registered template; replaced by the OTP. */
export const SMS_OTP_PLACEHOLDER = '{#number#}';

/** Default text = the DLT-registered OTP template. It must match the registration exactly. */
export const DEFAULT_SMS_OTP_MESSAGE =
  'Your OTP for Maximatech is {#number#}. Please do not share this OTP with anyone. This OTP is valid for 10 minutes.\nRegards,Maximatech\nTroishub';

/** Gateway replies that mean the message was not accepted, even with HTTP 200. */
const FAILURE_WORDS = /\b(error|invalid|fail(ed|ure)?|insufficient|denied|unauthori[sz]ed|blocked|wrong)\b/i;

/**
 * OTP by SMS through an HTTP "token key" gateway (GET request with the key, sender id, route,
 * DLT template id, number and message as query parameters). All values come from environment
 * variables. The gateway key, full numbers and message text are never logged.
 */
@Injectable()
export class SmsService {
  private readonly logger = new Logger(SmsService.name);
  private fetchImpl: FetchLike = (url, init) => fetch(url, init);

  constructor(private readonly config: ConfigService) {
    if (this.isConfigured()) this.logger.log('SMS gateway configured: mobile OTP login is sent by SMS.');
  }

  /** Test seam: inject a fake fetch. */
  static withFetch(config: ConfigLike, fetchImpl: FetchLike): SmsService {
    const svc = new SmsService(config as ConfigService);
    svc.fetchImpl = fetchImpl;
    return svc;
  }

  private str(key: string): string {
    return (this.config.get<string>(key) ?? '').toString().trim();
  }

  isConfigured(): boolean {
    const url = this.str('SMS_GATEWAY_URL');
    return /^https?:\/\//i.test(url) && this.str('SMS_AUTH_KEY').length > 0 && this.str('SMS_SENDER_ID').length > 0
      && this.str('SMS_TEMPLATE_ID').length > 0;
  }

  /** The OTP message: the configured template with the placeholder replaced by the code. */
  otpMessage(code: string): string {
    // Env files cannot hold real newlines easily: "\n" in SMS_OTP_MESSAGE means a line break.
    const tpl = (this.str('SMS_OTP_MESSAGE') || DEFAULT_SMS_OTP_MESSAGE).replace(/\\n/g, '\n');
    return tpl.split(SMS_OTP_PLACEHOLDER).join(code);
  }

  /** Builds the gateway URL. `mobile` is the 10-digit national number. */
  buildUrl(mobile: string, message: string): string {
    const url = new URL(this.str('SMS_GATEWAY_URL'));
    url.searchParams.set('authentic-key', this.str('SMS_AUTH_KEY'));
    url.searchParams.set('senderid', this.str('SMS_SENDER_ID'));
    url.searchParams.set('route', this.str('SMS_ROUTE') || '1');
    url.searchParams.set('number', `91${mobile}`);
    url.searchParams.set('message', message);
    url.searchParams.set('templateid', this.str('SMS_TEMPLATE_ID'));
    return url.toString();
  }

  async sendOtp(mobile: string, code: string): Promise<SmsResult> {
    if (!this.isConfigured()) return { ok: false, error: 'sms_not_configured' };
    if (!/^[6-9]\d{9}$/.test(mobile)) return { ok: false, error: 'invalid_recipient' };
    const url = this.buildUrl(mobile, this.otpMessage(code));

    const delays = [0, 2_000];
    let lastError = 'unknown';
    for (let attempt = 1; attempt <= delays.length; attempt++) {
      if (delays[attempt - 1]) await new Promise((r) => setTimeout(r, delays[attempt - 1]));
      try {
        const res = await this.fetchImpl(url, { signal: AbortSignal.timeout(10_000) });
        const body = (await res.text()).trim().slice(0, 300);
        if (res.ok && body && !FAILURE_WORDS.test(body)) {
          return { ok: true, messageId: body.replace(/\s+/g, ' ').slice(0, 190) };
        }
        lastError = `http_${res.status}:${body.replace(/\s+/g, ' ').slice(0, 80) || 'empty'}`;
        if (res.ok) break; // the gateway answered and refused: retrying will not help
      } catch (err) {
        lastError = (err as Error)?.name === 'TimeoutError' ? 'timeout' : 'network_error';
      }
    }
    this.logger.error(`OTP SMS to ${maskMobile(mobile)} failed: ${lastError}`);
    return { ok: false, error: lastError };
  }
}
