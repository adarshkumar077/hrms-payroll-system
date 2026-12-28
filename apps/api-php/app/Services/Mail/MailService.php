<?php

namespace App\Services\Mail;

use Closure;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Port of the sending path of apps/api/src/mail/mail.service.ts (used for login OTP emails).
 * Sends through Laravel's `smtp` mailer, which config/mail.php builds from the Node SMTP_* keys.
 * Up to 3 attempts (0 s, 2 s, 5 s) for transient errors; permanent errors (bad login, rejected
 * recipient: SMTP code >= 500) are not retried. MAIL_MAX_PER_MINUTE caps sends (cache-backed,
 * since PHP has no long-lived process). Never logs full recipients or bodies.
 *
 * Message: ['to', 'subject', 'text', 'html'?, 'category']. Result: ['ok', 'messageId'?, 'error'?, 'attempts'].
 */
class MailService
{
    /** @var Closure(array):?string  sends one message, returns the message id; throws on failure */
    private Closure $transport;

    /** @var Closure(int):void */
    private Closure $sleep;

    private bool $hasTransport;

    public function __construct(?Closure $transport = null, ?Closure $sleep = null, ?bool $hasTransport = null)
    {
        $this->transport = $transport ?? fn (array $msg) => $this->sendViaLaravel($msg);
        $this->sleep = $sleep ?? fn (int $ms) => usleep($ms * 1000);
        $this->hasTransport = $hasTransport ?? ($transport !== null || $this->isConfigured());
    }

    private function str(string $key): string
    {
        return trim((string) (config('auth.eitf.'.$key) ?? ''));
    }

    public static function maskEmail(?string $email): string
    {
        if ($email === null || ! str_contains($email, '@')) {
            return '***';
        }
        [$local, $domain] = explode('@', $email, 3) + [1 => ''];

        return mb_substr($local, 0, 1).'***@'.$domain;
    }

    /** Pragmatic address check used before sending. */
    public static function isDeliverableEmail(?string $email): bool
    {
        return is_string($email) && strlen($email) <= 254
            && (bool) preg_match('/^[^\s@<>()",;:]+@[^\s@<>()",;:]+\.[A-Za-z]{2,}$/', $email);
    }

    public function isConfigured(): bool
    {
        return $this->str('smtp_host') !== '' && self::isDeliverableEmail($this->str('smtp_from_email'));
    }

    /** @return array{name: string, address: string} */
    public function fromHeader(): array
    {
        return ['name' => $this->str('smtp_from_name') ?: 'EITF HRMS', 'address' => $this->str('smtp_from_email')];
    }

    private function maxPerMinute(): int
    {
        $n = (int) ($this->str('mail_max_per_minute') ?: 60);

        return $n > 0 ? $n : 60;
    }

    /** @return array{ok: bool, messageId?: ?string, error?: string, attempts: int} */
    public function send(array $msg): array
    {
        if (! $this->hasTransport) {
            return ['ok' => false, 'error' => 'smtp_not_configured', 'attempts' => 0];
        }
        if (! self::isDeliverableEmail($msg['to'] ?? null)) {
            return ['ok' => false, 'error' => 'invalid_recipient', 'attempts' => 0];
        }

        $now = (int) (microtime(true) * 1000);
        $sent = array_values(array_filter((array) Cache::get('mail:sent-timestamps', []), fn ($t) => $now - $t < 60_000));
        if (count($sent) >= $this->maxPerMinute()) {
            return ['ok' => false, 'error' => 'rate_limited', 'attempts' => 0];
        }
        $sent[] = $now;
        Cache::put('mail:sent-timestamps', $sent, 120);

        $delays = [0, 2000, 5000];
        $lastError = 'unknown';
        $category = (string) ($msg['category'] ?? 'mail');
        foreach ($delays as $i => $delay) {
            $attempt = $i + 1;
            if ($delay) {
                ($this->sleep)($delay);
            }
            try {
                $id = ($this->transport)($msg);

                return ['ok' => true, 'messageId' => is_string($id) ? $id : null, 'attempts' => $attempt];
            } catch (\Throwable $e) {
                $lastError = self::shortError($e);
                if (self::isPermanent($e)) {
                    Log::error("Email ({$category}) to ".self::maskEmail($msg['to'])." failed permanently: {$lastError}");

                    return ['ok' => false, 'error' => $lastError, 'attempts' => $attempt];
                }
            }
        }
        Log::error("Email ({$category}) to ".self::maskEmail($msg['to']).' failed after '.count($delays)." attempts: {$lastError}");

        return ['ok' => false, 'error' => $lastError, 'attempts' => count($delays)];
    }

    /** SMTP errors that will not succeed on retry (auth failure, rejected recipient/envelope). */
    public static function isPermanent(\Throwable $e): bool
    {
        $code = (int) $e->getCode();

        return $code >= 500 || in_array($code, [530, 534, 535], true);
    }

    public static function shortError(\Throwable $e): string
    {
        $code = (int) $e->getCode();
        $name = in_array($code, [530, 534, 535], true) ? 'EAUTH'
            : ($e instanceof TransportExceptionInterface ? 'ETRANSPORT' : 'ERROR');

        return mb_substr($name.($code ? ':'.$code : ''), 0, 80);
    }

    private function sendViaLaravel(array $msg): ?string
    {
        $from = $this->fromHeader();
        $sent = Mail::mailer('smtp')->send([], [], function (Message $m) use ($msg, $from) {
            $m->from($from['address'], $from['name'])->to($msg['to'])->subject($msg['subject']);
            $email = $m->getSymfonyMessage();
            $email->text($msg['text']);
            if (! empty($msg['html'])) {
                $email->html($msg['html']);
            }
        });

        return $sent?->getMessageId();
    }
}
