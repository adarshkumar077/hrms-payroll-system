<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Services\Reports\AttendanceReports;
use App\Services\Reports\MonthlyWorkbook;
use App\Services\Reports\ReportDocument;
use App\Services\Reports\ReportFormat;
use App\Support\AuthUser;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Super Admin attendance dashboard + attendance/payroll reports (JSON, Excel, PDF).
 * All figures come from MonthLedger (docs/ATTENDANCE-PAYROLL-RULES.md). Roles gated on the routes.
 */
class AttendanceReportsController extends Controller
{
    public function __construct(private readonly AttendanceReports $reports) {}

    private function query(Request $r): array
    {
        $num = function (string $k) use ($r): ?int {
            $v = $r->query($k);
            if ($v === null || $v === '') {
                return null;
            }
            if (! is_scalar($v) || ! is_numeric($v)) {
                throw new ApiException(400, "{$k} must be a number");
            }

            return (int) $v;
        };
        $str = fn (string $k) => is_string($r->query($k)) && $r->query($k) !== '' ? $r->query($k) : null;

        return ['year' => $num('year'), 'month' => $num('month'), 'from' => $str('from'), 'to' => $str('to'),
            'date' => $str('date'), 'employeeId' => $str('employeeId')];
    }

    /** GET attendance/dashboard/today?date=YYYY-MM-DD */
    public function dashboard(Request $r)
    {
        return $this->respond($this->reports->dashboard(AuthUser::of($r)->companyId, $this->query($r)['date']));
    }

    /** GET reports/attendance/{kind} */
    public function show(Request $r, string $kind)
    {
        return $this->respond($this->reports->report(AuthUser::of($r)->companyId, $kind, $this->query($r)));
    }

    /** GET reports/attendance/{kind}/export/{format}  (format: excel | pdf) */
    public function export(Request $r, string $kind, string $format)
    {
        $companyId = AuthUser::of($r)->companyId;
        $q = $this->query($r);
        $report = $this->reports->report($companyId, $kind, $q);

        if ($kind === 'complete-payroll') {
            $p = $report['period'];
            $ledgers = $this->reports->ledgers($companyId, $p['year'], $p['month'], $q['employeeId']);
            if ($format === 'excel') {
                $content = (new MonthlyWorkbook)->build($report['company'], $p['year'], $p['month'], $ledgers,
                    $q['employeeId'] ? null : $this->reports->payrollRun($companyId, $p['year'], $p['month']));

                return $this->download($content, sprintf('attendance-payroll-all-%04d-%02d.xlsx', $p['year'], $p['month']), 'xlsx');
            }

            return $this->download(ReportDocument::completePayrollPdf($report, $ledgers),
                sprintf('attendance-payroll-all-%04d-%02d.pdf', $p['year'], $p['month']), 'pdf');
        }

        return $format === 'excel'
            ? $this->download(ReportDocument::excel($report), ReportDocument::filename($report, 'xlsx'), 'xlsx')
            : $this->download(ReportDocument::pdf($report), ReportDocument::filename($report, 'pdf'), 'pdf');
    }

    private function download(string $content, string $filename, string $ext): Response
    {
        return new Response($content, 200, [
            'Content-Type' => $ext === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
