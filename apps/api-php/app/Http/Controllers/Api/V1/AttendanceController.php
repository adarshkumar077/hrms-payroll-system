<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\BiometricWebhookRequest;
use App\Http\Requests\Attendance\CorrectAttendanceRequest;
use App\Http\Requests\Attendance\ManualMarkRequest;
use App\Http\Requests\Attendance\MarkAttendanceRequest;
use App\Services\Attendance\AttendanceService;
use App\Services\Attendance\ObjectStorage;
use App\Services\Attendance\Tz;
use App\Support\AuthUser;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Port of apps/api/src/attendance/attendance.controller.ts (+ documents/storage.controller.ts for signed selfie URLs). */
class AttendanceController extends Controller
{
    public function __construct(private readonly AttendanceService $attendance) {}

    /** Node: `x ? Number(x) : undefined` */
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

    private function nowIst(): \Carbon\CarbonImmutable
    {
        return Tz::ist(now('UTC'));
    }

    private function dateParam(Request $r): string
    {
        $d = $r->query('date');

        return is_string($d) && $d !== '' ? $d : now('UTC')->format('Y-m-d');
    }

    public function mark(Request $request, MarkAttendanceRequest $body)
    {
        return $this->respond($this->attendance->mark(AuthUser::of($request), $body->dto()), 201);
    }

    public function mySummary(Request $request)
    {
        return $this->respond($this->attendance->mySummary(AuthUser::of($request), $this->num($request, 'year'), $this->num($request, 'month')));
    }

    public function myCalendar(Request $request)
    {
        return $this->respond($this->attendance->myCalendar(AuthUser::of($request), $this->num($request, 'year'), $this->num($request, 'month')));
    }

    public function console(Request $request)
    {
        return $this->respond($this->attendance->console(AuthUser::of($request)->companyId, $this->dateParam($request)));
    }

    public function monthly(Request $request)
    {
        $now = $this->nowIst();

        return $this->respond($this->attendance->monthlyGrid(
            AuthUser::of($request)->companyId,
            $this->num($request, 'year') ?? $now->year,
            $this->num($request, 'month') ?? $now->month,
        ));
    }

    public function sheet(Request $request)
    {
        $now = $this->nowIst();

        return $this->respond($this->attendance->attendanceSheet(AuthUser::of($request), [
            'employeeId' => $request->query('employeeId') ?: null,
            'year' => $this->num($request, 'year') ?? $now->year,
            'month' => $this->num($request, 'month') ?? $now->month,
        ]));
    }

    public function exportSheetExcel(Request $request)
    {
        $now = $this->nowIst();
        $file = $this->attendance->exportSheetExcel(AuthUser::of($request), [
            'employeeId' => $request->query('employeeId') ?: null,
            'year' => $this->num($request, 'year') ?? $now->year,
            'month' => $this->num($request, 'month') ?? $now->month,
            'scope' => $request->query('scope') === 'all' ? 'all' : 'one',
        ]);

        return new Response($file['content'], 200, [
            'Content-Type' => $file['contentType'],
            'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
        ]);
    }

    public function recordDetail(Request $request, string $employeeId, string $date)
    {
        return $this->respond($this->attendance->recordDetail(AuthUser::of($request), $employeeId, $date));
    }

    public function runSystemLogout()
    {
        return $this->respond($this->attendance->applySystemLogouts(), 201);
    }

    public function audit(Request $request)
    {
        return $this->respond($this->attendance->auditLogs(AuthUser::of($request), [
            'employeeId' => $request->query('employeeId') ?: null,
            'from' => $request->query('from'),
            'to' => $request->query('to'),
        ]));
    }

    public function manualMark(Request $request, ManualMarkRequest $body)
    {
        return $this->respond($this->attendance->manualMark(AuthUser::of($request), $body->dto()), 201);
    }

    public function correct(Request $request, CorrectAttendanceRequest $body, string $employeeId, string $date)
    {
        return $this->respond($this->attendance->correct(AuthUser::of($request), $employeeId, $date, $body->dto()));
    }

    public function counters(Request $request)
    {
        return $this->respond($this->attendance->counters(AuthUser::of($request)->companyId));
    }

    public function devices(Request $request)
    {
        return $this->respond($this->attendance->biometricDevices(AuthUser::of($request)->companyId));
    }

    public function team(Request $request)
    {
        return $this->respond($this->attendance->teamAttendance(AuthUser::of($request), $this->dateParam($request)));
    }

    /** ESSL / biometric webhook: public, authenticated by the shared device secret. */
    public function biometricWebhook(BiometricWebhookRequest $body, string $companyId)
    {
        return $this->respond($this->attendance->biometricWebhook($companyId, $body->dto()), 201);
    }

    /** GET /storage/object: HMAC-signed, short-lived link to a stored selfie (public). */
    public function storageObject(Request $request)
    {
        $key = $request->query('key');
        $exp = $request->query('exp');
        $sig = $request->query('sig');
        if (! is_string($key) || ! $exp || ! is_string($sig) || ! preg_match(ObjectStorage::SERVABLE, $key)) {
            throw new ApiException(403, 'Invalid link');
        }
        if (! is_numeric($exp) || ! ObjectStorage::verifySignature($key, (float) $exp, $sig)) {
            throw new ApiException(403, 'Link expired or invalid');
        }
        $bytes = ObjectStorage::get($key);
        if ($bytes === null) {
            throw new ApiException(404, 'File not found');
        }
        $type = str_ends_with($key, '.png') ? 'image/png' : (str_ends_with($key, '.webp') ? 'image/webp' : 'image/jpeg');

        return new Response($bytes, 200, ['Content-Type' => $type, 'Content-Disposition' => 'inline']);
    }
}
