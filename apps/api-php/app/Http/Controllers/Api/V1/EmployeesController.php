<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Employees\ChangeUsernameRequest;
use App\Http\Requests\Employees\CreateEmployeeRequest;
use App\Http\Requests\Employees\EmployeeQueryRequest;
use App\Http\Requests\Employees\PayrollConfigRequest;
use App\Http\Requests\Employees\ResetCredentialsRequest;
use App\Http\Requests\Employees\UpdateEmployeeRequest;
use App\Http\Requests\Employees\UpdateEmployeeStatusRequest;
use App\Http\Requests\Employees\UpdateMyProfileRequest;
use App\Services\Employees\EmployeePayrollService;
use App\Services\Employees\EmployeeService;
use App\Support\AuthUser;
use Illuminate\Http\Request;

/** Port of apps/api/src/employees/employees.controller.ts. */
class EmployeesController extends Controller
{
    public function __construct(
        private readonly EmployeeService $employees,
        private readonly EmployeePayrollService $payroll,
    ) {}

    public function index(EmployeeQueryRequest $request)
    {
        return $this->respond($this->employees->list(AuthUser::of($request)->companyId, $request->dto()));
    }

    public function store(CreateEmployeeRequest $request)
    {
        return $this->respond($this->employees->create(AuthUser::of($request), $request->dto()), 201);
    }

    public function nextCode(Request $request)
    {
        return $this->respond($this->employees->suggestNextCode(AuthUser::of($request)->companyId));
    }

    public function checkCode(Request $request)
    {
        $code = $request->query('code');
        $exclude = $request->query('excludeId');

        return $this->respond($this->employees->isEmployeeCodeAvailable(
            AuthUser::of($request)->companyId, is_string($code) ? $code : '', is_string($exclude) && $exclude !== '' ? $exclude : null,
        ));
    }

    public function show(Request $request, string $id)
    {
        return $this->respond($this->employees->getById(AuthUser::of($request)->companyId, $id));
    }

    public function update(UpdateEmployeeRequest $request, string $id)
    {
        return $this->respond($this->employees->update(AuthUser::of($request), $id, $request->dto()));
    }

    public function updateStatus(UpdateEmployeeStatusRequest $request, string $id)
    {
        return $this->respond($this->employees->updateStatus(AuthUser::of($request), $id, $request->dto()));
    }

    public function resetCredentials(ResetCredentialsRequest $request, string $id)
    {
        return $this->respond($this->employees->resetCredentials(AuthUser::of($request), $id, $request->dto()), 201);
    }

    public function loginInfo(Request $request, string $id)
    {
        return $this->respond($this->employees->getLoginInfo(AuthUser::of($request), $id));
    }

    public function changeUsername(ChangeUsernameRequest $request, string $id)
    {
        return $this->respond($this->employees->changeUsername(AuthUser::of($request), $id, $request->dto()['username']));
    }

    public function lock(Request $request, string $id)
    {
        return $this->respond($this->employees->setAccountLock(AuthUser::of($request), $id, true), 201);
    }

    public function unlock(Request $request, string $id)
    {
        return $this->respond($this->employees->setAccountLock(AuthUser::of($request), $id, false), 201);
    }

    public function destroy(Request $request, string $id)
    {
        $reason = $request->query('reason');

        return $this->respond($this->employees->remove(AuthUser::of($request), $id, is_string($reason) && $reason !== '' ? $reason : null));
    }

    public function myProfile(Request $request)
    {
        return $this->respond($this->employees->getMe(AuthUser::of($request)));
    }

    public function updateMyProfile(UpdateMyProfileRequest $request)
    {
        $this->employees->updateMyProfile(AuthUser::of($request), $request->dto());
    }

    public function mySalaryTracker(Request $request)
    {
        $u = AuthUser::of($request);
        if (! $u->employeeId) {
            throw new ApiException(403, 'No employee profile');
        }

        return $this->respond($this->payroll->salaryTracker($u, $u->employeeId, $this->int($request->query('year')), $this->int($request->query('month'))));
    }

    public function getPayrollConfig(Request $request, string $id)
    {
        return $this->respond($this->payroll->getConfig(AuthUser::of($request), $id));
    }

    public function upsertPayrollConfig(PayrollConfigRequest $request, string $id)
    {
        return $this->respond($this->payroll->upsertConfig(AuthUser::of($request), $id, $request->dto()));
    }

    public function previewPayrollConfig(PayrollConfigRequest $request, string $id)
    {
        return $this->respond($this->payroll->previewConfig(AuthUser::of($request), $id, $request->dto()), 201);
    }

    public function payrollHistory(Request $request, string $id)
    {
        return $this->respond($this->payroll->payrollHistory(AuthUser::of($request), $id));
    }

    public function salaryTracker(Request $request, string $id)
    {
        return $this->respond($this->payroll->salaryTracker(AuthUser::of($request), $id, $this->int($request->query('year')), $this->int($request->query('month'))));
    }

    private function int(mixed $v): ?int
    {
        return is_string($v) && $v !== '' && is_numeric($v) ? (int) $v : null;
    }
}
