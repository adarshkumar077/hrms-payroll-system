<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shifts\AssignShiftRequest;
use App\Http\Requests\Shifts\BulkAssignShiftRequest;
use App\Http\Requests\Shifts\CreateShiftRequest;
use App\Http\Requests\Shifts\ReviewShiftChangeRequest;
use App\Http\Requests\Shifts\ShiftChangeRequestRequest;
use App\Http\Requests\Shifts\UpdateShiftRequest;
use App\Services\Shifts\ShiftService;
use App\Support\AuthUser;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Port of apps/api/src/shifts/shifts.controller.ts. */
class ShiftsController extends Controller
{
    public function __construct(private readonly ShiftService $shifts) {}

    public function index(Request $request)
    {
        return $this->respond($this->shifts->listShifts(AuthUser::of($request)->companyId));
    }

    public function seedDefaults(Request $request)
    {
        return $this->respond($this->shifts->ensureDefaultShifts(AuthUser::of($request)->companyId), 201);
    }

    public function store(CreateShiftRequest $request)
    {
        $u = AuthUser::of($request);

        return $this->respond($this->shifts->createShift($u->companyId, $u->id, $request->dto()), 201);
    }

    public function update(UpdateShiftRequest $request, string $id)
    {
        $u = AuthUser::of($request);

        return $this->respond($this->shifts->updateShift($u->companyId, $u->id, $id, $request->dto()));
    }

    public function roster(Request $request)
    {
        $from = $request->query('from');
        $f = is_string($from) && $from !== '' ? $from : gmdate('Y-m-d');
        $to = $request->query('to');
        $t = is_string($to) && $to !== '' ? $to : $f;

        return $this->respond($this->shifts->roster(AuthUser::of($request)->companyId, $f, $t));
    }

    public function assign(AssignShiftRequest $request)
    {
        $u = AuthUser::of($request);

        return $this->respond($this->shifts->assign($u->companyId, $u->id, $request->dto()), 201);
    }

    public function bulk(BulkAssignShiftRequest $request)
    {
        $u = AuthUser::of($request);

        return $this->respond($this->shifts->bulkAssign($u->companyId, $u->id, $request->dto()), 201);
    }

    public function myShift(Request $request)
    {
        $date = $request->query('date');
        $row = $this->shifts->myShift(AuthUser::of($request), is_string($date) && $date !== '' ? $date : null);
        if ($row === null) {
            return new Response('', 200); // Nest sends an empty body for a null result
        }

        return $this->respond($row);
    }

    public function requestChange(ShiftChangeRequestRequest $request)
    {
        return $this->respond($this->shifts->requestChange(AuthUser::of($request), $request->dto()), 201);
    }

    public function listChanges(Request $request)
    {
        $status = $request->query('status');

        return $this->respond($this->shifts->listChangeRequests(AuthUser::of($request)->companyId, is_string($status) && $status !== '' ? $status : null));
    }

    public function review(ReviewShiftChangeRequest $request, string $id)
    {
        return $this->respond($this->shifts->reviewChange(AuthUser::of($request), $id, $request->dto()), 201);
    }
}
