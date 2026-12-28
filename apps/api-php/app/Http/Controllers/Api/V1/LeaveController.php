<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Leave\AdjustBalanceRequest;
use App\Http\Requests\Leave\ApplyLeaveRequest;
use App\Http\Requests\Leave\EncashLeaveRequest;
use App\Http\Requests\Leave\ReviewLeaveRequest;
use App\Services\Attendance\Tz;
use App\Services\Leave\LeaveService;
use App\Support\AuthUser;
use Illuminate\Http\Request;

/** Port of apps/api/src/leave/leave.controller.ts. */
class LeaveController extends Controller
{
    public function __construct(private readonly LeaveService $leave) {}

    private function num(Request $r, string $key): ?int
    {
        $v = $r->query($key);
        if ($v === null || $v === '' || ! is_scalar($v)) {
            return null;
        }
        if (! is_numeric($v)) {
            throw new ApiException(400, "{$key} must be a number");
        }

        return (int) $v;
    }

    public function listTypes(Request $request)
    {
        return $this->respond($this->leave->ensureDefaultTypes(AuthUser::of($request)->companyId));
    }

    public function seedTypes(Request $request)
    {
        return $this->respond($this->leave->ensureDefaultTypes(AuthUser::of($request)->companyId), 201);
    }

    public function myBalances(Request $request)
    {
        return $this->respond($this->leave->myBalances(AuthUser::of($request), $this->num($request, 'year')));
    }

    public function empBalances(Request $request, string $employeeId)
    {
        return $this->respond($this->leave->balancesForEmployee(AuthUser::of($request)->companyId, $employeeId, $this->num($request, 'year')));
    }

    public function apply(Request $request, ApplyLeaveRequest $body)
    {
        return $this->respond($this->leave->apply(AuthUser::of($request), $body->dto()), 201);
    }

    public function myApps(Request $request)
    {
        return $this->respond($this->leave->myApplications(AuthUser::of($request)));
    }

    public function withdraw(Request $request, string $id)
    {
        return $this->respond($this->leave->cancel(AuthUser::of($request), $id));
    }

    /** HR / SA cancel of a pending or approved leave. Body: {comment?: string}. */
    public function hrCancel(Request $request, string $id)
    {
        $comment = $request->input('comment');
        if ($comment !== null && ! is_string($comment)) {
            throw new ApiException(400, 'comment must be a string');
        }

        return $this->respond($this->leave->hrCancel(AuthUser::of($request), $id, $comment), 201);
    }

    public function queue(Request $request)
    {
        return $this->respond($this->leave->approvalQueue(AuthUser::of($request)));
    }

    public function review(Request $request, ReviewLeaveRequest $body, string $id)
    {
        return $this->respond($this->leave->review(AuthUser::of($request), $id, $body->dto()), 201);
    }

    public function calendar(Request $request)
    {
        $user = AuthUser::of($request);
        $year = Tz::ist(now('UTC'))->year;
        $f = $request->query('from') ?: sprintf('%d-01-01', $year);
        $t = $request->query('to') ?: sprintf('%d-12-31', $year);
        $employeeId = $request->query('employeeId') ?: null;

        if ($user->isPrivileged()) {
            $scoped = $employeeId;
        } else {
            if ($employeeId && $employeeId !== $user->employeeId) {
                throw new ApiException(403, 'You can only view your own leave calendar');
            }
            if (! $user->employeeId) {
                throw new ApiException(403, 'No employee profile linked');
            }
            $scoped = $user->employeeId;
        }

        return $this->respond($this->leave->calendar(
            $user->companyId, (string) $f, (string) $t, $scoped,
            $request->query('status') ?: null, $request->query('department') ?: null, $request->query('search') ?: null,
        ));
    }

    public function balanceSheet(Request $request)
    {
        return $this->respond($this->leave->balanceSheet(AuthUser::of($request)->companyId, $this->num($request, 'year')));
    }

    public function runAccrual(Request $request)
    {
        return $this->respond($this->leave->runMonthlyAccrual(AuthUser::of($request)->companyId), 201);
    }

    public function runCarry(Request $request)
    {
        $y = $this->num($request, 'fromYear') ?? (Tz::ist(now('UTC'))->year - 1);

        return $this->respond($this->leave->runCarryForward(AuthUser::of($request)->companyId, $y), 201);
    }

    public function adjust(Request $request, AdjustBalanceRequest $body)
    {
        return $this->respond($this->leave->adjust(AuthUser::of($request), $body->dto()), 201);
    }

    public function encash(Request $request, EncashLeaveRequest $body, string $employeeId)
    {
        return $this->respond($this->leave->encashForEmployee(AuthUser::of($request), $employeeId, $body->dto()), 201);
    }

    public function ledger(Request $request, string $employeeId)
    {
        return $this->respond($this->leave->ledger(AuthUser::of($request)->companyId, $employeeId));
    }
}
