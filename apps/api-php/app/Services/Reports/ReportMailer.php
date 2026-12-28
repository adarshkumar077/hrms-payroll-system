<?php

namespace App\Services\Reports;

use Illuminate\Support\Facades\Mail;

/**
 * SMTP sender for report emails (Node: MailService with SMTP_* env). Bound in the container so
 * tests can swap it; configured only when SMTP_HOST and a valid SMTP_FROM_EMAIL are set.
 */
class ReportMailer
{
    private function env(string $key): string
    {
        return trim((string) env($key, ''));
    }

    public static function mask(?string $email): string
    {
        if (! $email || ! str_contains($email, '@')) {
            return '***';
        }
        [$local, $domain] = explode('@', $email, 2);

        return substr($local, 0, 1).'***@'.$domain;
    }

    public function isConfigured(): bool
    {
        return $this->env('SMTP_HOST') !== '' && filter_var($this->env('SMTP_FROM_EMAIL'), FILTER_VALIDATE_EMAIL) !== false;
    }

    /** @return array{ok:bool, attempts:int, error:?string} */
    public function sendCsv(string $to, string $subject, string $text, string $filename, string $csv): array
    {
        $port = (int) ($this->env('SMTP_PORT') ?: 587);
        $secure = $this->env('SMTP_SECURE') !== '' ? $this->env('SMTP_SECURE') === 'true' : $port === 465;
        config(['mail.mailers.report_smtp' => array_filter([
            'transport' => 'smtp',
            'host' => $this->env('SMTP_HOST'),
            'port' => $port,
            'scheme' => $secure ? 'smtps' : 'smtp',
            'username' => $this->env('SMTP_USER') ?: null,
            'password' => $this->env('SMTP_PASSWORD') ?: null,
            'timeout' => 20,
        ], fn ($v) => $v !== null)]);
        try {
            Mail::mailer('report_smtp')->raw($text, function ($m) use ($to, $subject, $filename, $csv) {
                $m->from($this->env('SMTP_FROM_EMAIL'), $this->env('SMTP_FROM_NAME') ?: 'EITF HRMS')
                    ->to($to)->subject($subject)
                    ->attachData($csv, $filename, ['mime' => 'text/csv; charset=utf-8']);
            });

            return ['ok' => true, 'attempts' => 1, 'error' => null];
        } catch (\Throwable $e) {
            return ['ok' => false, 'attempts' => 1, 'error' => $e->getMessage()];
        }
    }
}
