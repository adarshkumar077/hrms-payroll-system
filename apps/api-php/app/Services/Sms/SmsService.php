<?php

namespace App\Services\Sms;

use App\Services\Otp\Mobile;
use Closure;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Port of apps/api/src/sms/sms.service.ts: OTP by SMS through an HTTP "token key" gateway
 * (GET with key, sender id, route, DLT template id, number and message as query parameters).
 * Settings come from the SMS_* env keys (config/auth.php `eitf`). The key, full numbers and the
 * message text are never logged. Internal only: no HTTP route.
 *
 * Result shape: ['ok' => bool, 'messageId' => ?string, 'error' => ?string].
 */
class SmsService
{
    /** DLT variable placeholder in the registered template; replaced by the OTP. */
    public const PLACEHOLDER = '{#number#}';

    /** Default text = the DLT-registered OTP template. It must match the registration exactly. */
    public const DEFAULT_OTP_MESSAGE = "Your OTP for Maximatech is {#number#}. Please do not share this OTP with anyone. This OTP is valid for 10 minutes.\nRegards,Maximatech\nTroishub";

    /** Gateway replies that mean the message was not accepted, even with HTTP 200. */
    private const FAILURE_WORDS = '/\b(error|invalid|fail(ed|ure)?|insufficient|denied|unauthori[sz]ed|blocked|wrong)\b/i';

    /** @var Closure(int):void  test seam for the retry delay (milliseconds) */
    private Closure $sleep;

    public function __construct(?Closure $sleep = null)
    {
        $this->sleep = $sleep ?? fn (int $ms) => usleep($ms * 1000);
    }

    private function str(string $key): string
    {
        return trim((string) (config('auth.eitf.'.$key) ?? ''));
    }

    public function isConfigured(): bool
    {
        return (bool) preg_match('#^https?://#i', $this->str('sms_gateway_url'))
            && $this->str('sms_auth_key') !== ''
            && $this->str('sms_sender_id') !== ''
            && $this->str('sms_template_id') !== '';
    }

    /** The configured template with the placeholder replaced by the code ("\n" in env = newline). */
    public function otpMessage(string $code): string
    {
        $tpl = str_replace('\\n', "\n", $this->str('sms_otp_message') ?: self::DEFAULT_OTP_MESSAGE);

        return str_replace(self::PLACEHOLDER, $code, $tpl);
    }

    /** Gateway URL for a 10-digit national number (existing query parameters are kept). */
    public function buildUrl(string $mobile, string $message): string
    {
        $url = $this->str('sms_gateway_url');
        $hash = '';
        if (($p = strpos($url, '#')) !== false) {
            $hash = substr($url, $p);
            $url = substr($url, 0, $p);
        }
        $query = [];
        if (($q = strpos($url, '?')) !== false) {
            parse_str(substr($url, $q + 1), $query);
            $url = substr($url, 0, $q);
        }
        $query['authentic-key'] = $this->str('sms_auth_key');
        $query['senderid'] = $this->str('sms_sender_id');
        $query['route'] = $this->str('sms_route') ?: '1';
        $query['number'] = '91'.$mobile;
        $query['message'] = $message;
        $query['templateid'] = $this->str('sms_template_id');

        return $url.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC1738).$hash;
    }

    /** @return array{ok: bool, messageId?: string, error?: string} */
    public function sendOtp(string $mobile, string $code): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'error' => 'sms_not_configured'];
        }
        if (! preg_match('/^[6-9]\d{9}$/', $mobile)) {
            return ['ok' => false, 'error' => 'invalid_recipient'];
        }
        $url = $this->buildUrl($mobile, $this->otpMessage($code));

        $delays = [0, 2000];
        $lastError = 'unknown';
        foreach ($delays as $delay) {
            if ($delay) {
                ($this->sleep)($delay);
            }
            try {
                $res = Http::timeout(10)->get($url);
                $body = mb_substr(trim($res->body()), 0, 300);
                $ok = $res->successful();
                if ($ok && $body !== '' && ! preg_match(self::FAILURE_WORDS, $body)) {
                    return ['ok' => true, 'messageId' => mb_substr(preg_replace('/\s+/', ' ', $body), 0, 190)];
                }
                $short = mb_substr(preg_replace('/\s+/', ' ', $body), 0, 80);
                $lastError = 'http_'.$res->status().':'.($short !== '' ? $short : 'empty');
                if ($ok) {
                    break; // the gateway answered and refused: retrying will not help
                }
            } catch (\Throwable $e) {
                // ConnectionException (cURL 28 "timed out") → 'timeout', anything else → 'network_error'.
                $lastError = preg_match('/timed? ?out|cURL error 28/i', $e->getMessage()) ? 'timeout' : 'network_error';
            }
        }
        Log::error('OTP SMS to '.Mobile::mask($mobile).' failed: '.$lastError);

        return ['ok' => false, 'error' => $lastError];
    }
}
