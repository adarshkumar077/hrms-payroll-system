<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Payroll\Exports\PayrollExportsService;
use App\Support\AuthUser;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Port of apps/api/src/payroll/exports/payroll-exports.controller.ts. */
class PayrollExportsController extends Controller
{
    public function __construct(private readonly PayrollExportsService $exports) {}

    /** Attachment response like Nest's StreamableFile + exposed custom headers. */
    private function send(array $file, array $extra = []): Response
    {
        $headers = [
            'Content-Type' => $file['contentType'],
            'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
            'Access-Control-Expose-Headers' => implode(', ', ['Content-Disposition', ...array_keys($extra)]),
        ];
        foreach ($extra as $k => $v) {
            $headers[$k] = (string) $v;
        }

        return response($file['content'], 200, $headers);
    }

    public function validation(Request $r, string $id)
    {
        return $this->respond($this->exports->validation(AuthUser::of($r), $id));
    }

    public function pfEcr(Request $r, string $id)
    {
        $f = $this->exports->pfEcr(AuthUser::of($r), $id);

        return $this->send($f, ['X-Missing-UAN' => $f['missingUan'], 'X-Rows-Included' => $f['included']]);
    }

    public function esi(Request $r, string $id)
    {
        return $this->send($this->exports->esiSheet(AuthUser::of($r), $id));
    }

    public function bank(Request $r, string $id)
    {
        return $this->send($this->exports->bankCsv(AuthUser::of($r), $id));
    }

    public function tds(Request $r)
    {
        $fy = $r->query('fy');

        return $this->send($this->exports->tds(AuthUser::of($r), is_string($fy) ? $fy : null, $r->query('format') === 'csv' ? 'csv' : 'excel'));
    }
}
