<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Payroll\TaxOpeningService;
use App\Support\AuthUser;
use Illuminate\Http\Request;

/** Port of apps/api/src/payroll/tax-opening/tax-opening.controller.ts (SUPER_ADMIN; body not DTO-validated). */
class PayrollTaxOpeningController extends Controller
{
    public function __construct(private readonly TaxOpeningService $svc) {}

    public function list(Request $r)
    {
        $fy = $r->query('financialYear');

        return $this->respond($this->svc->list(AuthUser::of($r), is_string($fy) ? $fy : null));
    }

    public function save(Request $r)
    {
        return $this->respond($this->svc->save(AuthUser::of($r), $r->json()->all()));
    }

    public function remove(Request $r, string $id)
    {
        return $this->respond($this->svc->remove(AuthUser::of($r), $id));
    }
}
