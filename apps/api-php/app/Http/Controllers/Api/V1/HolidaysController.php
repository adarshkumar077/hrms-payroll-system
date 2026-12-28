<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Holidays\CreateHolidayRequest;
use App\Http\Requests\Holidays\HolidayImportRequest;
use App\Http\Requests\Holidays\QuickAttendanceRequest;
use App\Http\Requests\Holidays\UpdateHolidayRequest;
use App\Services\Holidays\HolidayService;
use App\Support\AuthUser;
use Illuminate\Http\Request;

/** Port of apps/api/src/holidays/holidays.controller.ts. */
class HolidaysController extends Controller
{
    public function __construct(private readonly HolidayService $holidays) {}

    public function index(Request $request)
    {
        $u = AuthUser::of($request);

        return $this->respond($this->holidays->list($u->companyId, [
            'year' => $this->num($request->query('year')),
            'month' => $this->num($request->query('month')),
            'status' => $this->str($request->query('status')),
            'paid' => $this->str($request->query('paid')),
            'q' => $this->str($request->query('q')),
        ]));
    }

    public function store(CreateHolidayRequest $request)
    {
        $u = AuthUser::of($request);

        return $this->respond($this->holidays->create($u->companyId, $u->id, $request->dto()), 201);
    }

    public function quick(QuickAttendanceRequest $request)
    {
        $u = AuthUser::of($request);

        return $this->respond($this->holidays->quickUpsert($u->companyId, $u->id, $request->dto()), 201);
    }

    public function import(HolidayImportRequest $request)
    {
        $u = AuthUser::of($request);

        return $this->respond($this->holidays->importRows($u->companyId, $u->id, $request->dto()), 201);
    }

    public function audit(Request $request)
    {
        $limit = $this->num($request->query('limit'));

        return $this->respond($this->holidays->auditTrail(AuthUser::of($request), $limit ?: 100));
    }

    public function update(UpdateHolidayRequest $request, string $id)
    {
        $u = AuthUser::of($request);

        return $this->respond($this->holidays->update($u->companyId, $u->id, $id, $request->dto()));
    }

    public function destroy(Request $request, string $id)
    {
        $u = AuthUser::of($request);

        return $this->respond($this->holidays->remove($u->companyId, $u->id, $id));
    }

    public function myCalendar(Request $request)
    {
        $u = AuthUser::of($request);
        if (! $u->employeeId) {
            return $this->respond(['holidays' => [], 'weeklyOffDays' => [0], 'paidSaturday' => false]);
        }

        return $this->respond($this->holidays->calendarForEmployee($u->companyId, $u->employeeId, $this->num($request->query('year'))));
    }

    public function employeeCalendar(Request $request, string $employeeId)
    {
        $u = AuthUser::of($request);

        return $this->respond($this->holidays->calendarForEmployee($u->companyId, $employeeId, $this->num($request->query('year'))));
    }

    private function num(mixed $v): ?int
    {
        return is_string($v) && $v !== '' && is_numeric($v) ? (int) $v : null;
    }

    private function str(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }
}
