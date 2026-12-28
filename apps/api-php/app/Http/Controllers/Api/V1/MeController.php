<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\SelfService\EssService;
use App\Support\AuthUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/** ESS aggregation routes (apps/api/src/aggregation/aggregation.controller.ts, `me*` only). */
class MeController extends Controller
{
    public function __construct(private readonly EssService $ess) {}

    private function num(Request $r, string $key): ?int
    {
        $v = $r->query($key);

        return is_scalar($v) && is_numeric($v) ? (int) $v : null;
    }

    public function home(Request $r)
    {
        return $this->respond($this->ess->home(AuthUser::of($r)));
    }

    public function attendance(Request $r)
    {
        return $this->respond($this->ess->myAttendance(AuthUser::of($r), $this->num($r, 'year'), $this->num($r, 'month')));
    }

    public function payslips(Request $r)
    {
        return $this->respond($this->ess->myPayslips(AuthUser::of($r)));
    }

    public function reports(Request $r)
    {
        return $this->respond($this->ess->myReports(AuthUser::of($r)));
    }

    public function patchProfile(Request $r)
    {
        $this->ess->patchProfile();
    }

    public function salary(Request $r)
    {
        return $this->respond($this->ess->mySalary(AuthUser::of($r)));
    }

    public function deposits(Request $r)
    {
        return $this->respond($this->ess->myDeposits(AuthUser::of($r)));
    }

    public function loans(Request $r)
    {
        return $this->respond($this->ess->myLoans(AuthUser::of($r)));
    }

    public function advances(Request $r)
    {
        return $this->respond($this->ess->myAdvances(AuthUser::of($r)));
    }

    /**
     * POST me/attendance/punch and POST me/leaves are aliases of me/attendance/mark and
     * me/leave/apply (owned by the attendance / leave modules). The request is re-dispatched to
     * the target route, so this module needs no dependency on their services.
     */
    public function alias(Request $r, string $target)
    {
        $sub = Request::create('/api/v1/'.$target, 'POST', [], $r->cookies->all(), $r->files->all(), $r->server->all(), $r->getContent());
        $sub->headers->replace($r->headers->all());

        return Route::dispatch($sub);
    }
}
