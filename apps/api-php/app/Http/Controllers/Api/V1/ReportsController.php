<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Reports\ReportExportService;
use App\Services\Reports\ReportsService;
use App\Support\AuthUser;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Port of apps/api/src/reports/reports.controller.ts. Role gates are on the routes. */
class ReportsController extends Controller
{
    public function __construct(private readonly ReportsService $reports, private readonly ReportExportService $exports) {}

    private function num(Request $r, string $key): ?int
    {
        $v = $r->query($key);

        return is_scalar($v) && is_numeric($v) ? (int) $v : null;
    }

    private function q(Request $r): array
    {
        return ['year' => $this->num($r, 'year'), 'month' => $this->num($r, 'month')];
    }

    private function cid(Request $r): string
    {
        return AuthUser::of($r)->companyId;
    }

    private function download(array $f): Response
    {
        return new Response($f['content'], 200, [
            'Content-Type' => $f['contentType'],
            'Content-Disposition' => 'attachment; filename="'.$f['filename'].'"',
        ]);
    }

    public function attendance(Request $r)
    {
        return $this->respond($this->reports->attendance($this->cid($r), $this->num($r, 'year'), $this->num($r, 'month')));
    }

    public function leave(Request $r)
    {
        return $this->respond($this->reports->leave($this->cid($r), $this->num($r, 'year')));
    }

    public function payroll(Request $r)
    {
        return $this->respond($this->reports->payroll($this->cid($r), $this->num($r, 'year'), $this->num($r, 'month')));
    }

    public function employee(Request $r)
    {
        return $this->respond($this->reports->employee($this->cid($r)));
    }

    public function department(Request $r)
    {
        return $this->respond($this->reports->department($this->cid($r)));
    }

    public function cost(Request $r)
    {
        return $this->respond($this->reports->cost($this->cid($r)));
    }

    public function compliance(Request $r)
    {
        return $this->respond($this->reports->compliance($this->cid($r), $this->num($r, 'year'), $this->num($r, 'month')));
    }

    public function audit(Request $r)
    {
        return $this->respond($this->reports->audit($this->cid($r), $this->num($r, 'limit') ?: 200));
    }

    public function balance(Request $r, string $kind)
    {
        $d = $this->reports->resolveBalance($this->cid($r), strtolower($kind), $this->q($r));

        return $this->respond($d);
    }

    /** GET reports/{kind}/export/{format}  and  GET balance-sheets/{kind}/export/{format} */
    public function export(Request $r, string $kind, string $format)
    {
        $balance = $r->is('api/v1/balance-sheets/*');
        $d = $balance
            ? $this->reports->resolveBalance($this->cid($r), strtolower($kind), $this->q($r))
            : $this->reports->resolveReport($this->cid($r), $kind, $this->q($r));
        $f = $this->exports->file($format, $d['title'], $d['rows']);
        if ($format === 'pdf') {
            return new Response($f['content'], 200, ['Content-Type' => 'text/html; charset=utf-8']);
        }

        return $this->download($f);
    }

    public function email(Request $r, string $kind)
    {
        $user = AuthUser::of($r);
        $balance = $r->is('api/v1/balance-sheets/*');
        $d = $balance
            ? $this->reports->resolveBalance($user->companyId, strtolower($kind), $this->q($r))
            : $this->reports->resolveReport($user->companyId, $kind, $this->q($r));

        return $this->respond($this->exports->email($user->companyId, $user->id, $d['title'], $d['rows'], $user->email), 201);
    }
}
