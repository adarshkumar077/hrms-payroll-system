<?php

namespace App\Services\Reports;

use App\Exceptions\ApiException;
use App\Support\Cuid;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** exportCsv/Excel/Html + exportEmail from reports.service.ts. */
class ReportExportService
{
    public function __construct(private readonly ReportMailer $mailer) {}

    /** @return array{filename:string, content:string, contentType:string} */
    public function file(string $format, string $title, array $rows): array
    {
        return ExportEngine::build($format, $title, Money::serializeMoney($rows));
    }

    public function email(string $companyId, string $actorId, string $title, array $rows, ?string $recipient): array
    {
        // Sent only to the requesting user's own registered email (never an arbitrary address).
        if (! $this->mailer->isConfigured()) {
            throw new ApiException(503, 'Email (SMTP) is not configured. Download the report instead, or ask the administrator to set up email.');
        }
        if (! $recipient) {
            throw new ApiException(400, 'Your account has no email address to send the report to.');
        }
        $csv = ExportEngine::rowsToCsv(Money::serializeMoney($rows));
        $safe = substr(preg_replace('/\s+/', '_', trim((string) preg_replace('/[^A-Za-z0-9 _-]+/', '', $title))), 0, 80) ?: 'report';
        $n = count($rows);
        $masked = ReportMailer::mask($recipient);
        $result = $this->mailer->sendCsv(
            $recipient,
            "EITF HRMS report: {$title}",
            "Your requested report \"{$title}\" ({$n} row(s)) is attached as CSV.\n\nThis email contains confidential HR data. Do not forward it outside the company.",
            "{$safe}.csv",
            "\u{FEFF}".$csv,
        );
        // Delivery log holds counts and status only, never the report contents.
        DB::table('notification_dispatch_logs')->insert([
            'id' => Cuid::generate(),
            'company_id' => $companyId,
            'channel' => 'EMAIL',
            'recipient' => $masked,
            'title' => "Report: {$title}",
            'body' => "Rows: {$n}",
            'status' => $result['ok'] ? 'SENT' : 'FAILED',
            'meta' => json_encode(['actorId' => $actorId, 'attempts' => $result['attempts'], 'error' => $result['error'] ?? null]),
        ]);
        if (! $result['ok']) {
            throw new ApiException(503, 'The report email could not be sent. Please download it instead.');
        }
        DB::table('notifications')->insert([
            'id' => Cuid::generate(),
            'company_id' => $companyId,
            'user_id' => $actorId,
            'title' => "Report emailed: {$title}",
            'body' => "\"{$title}\" ({$n} row(s)) was sent to {$masked}.",
            'category' => 'report',
            'status' => 'SENT',
        ]);

        return ['ok' => true, 'rows' => $n, 'channel' => 'EMAIL', 'sentTo' => $masked];
    }
}
