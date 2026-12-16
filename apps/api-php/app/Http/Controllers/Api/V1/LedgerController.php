<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Services\Attendance\Tz;
use App\Services\Ledger\MonthLedger;
use App\Support\AuthUser;
use Illuminate\Http\Request;

/**
 * Month ledger (docs/ATTENDANCE-PAYROLL-RULES.md): day-wise status + earnings, counts, incentive,
 * deductions and net for one employee-month, or every active employee (HR/Admin/SA).
 * Employees only ever get their own ledger. Location fields are not part of the ledger.
 */
class LedgerController extends Controller
{
    public function __construct(private readonly MonthLedger $ledger) {}

    private function ym(Request $r): array
    {
        $now = Tz::ist(now('UTC'));
        $y = $r->query('year', $now->year);
        $m = $r->query('month', $now->month);
        if (! is_numeric($y) || ! is_numeric($m) || (int) $m < 1 || (int) $m > 12 || (int) $y < 2000 || (int) $y > 2100) {
            throw new ApiException(400, 'year and month must be valid numbers');
        }

        return [(int) $y, (int) $m];
    }

    /** GET attendance/ledger?year&month[&employeeId] */
    public function show(Request $request)
    {
        $u = AuthUser::of($request);
        [$y, $m] = $this->ym($request);
        $privileged = $u->hasRole('SUPER_ADMIN', 'HR', 'ADMIN');
        $employeeId = $privileged ? ($request->query('employeeId') ?: null) : $u->employeeId;
        if (! $privileged && ! $employeeId) {
            throw new ApiException(403, 'No employee profile linked');
        }
        if ($employeeId) {
            $exists = \App\Models\Employee::where('company_id', $u->companyId)->where('id', $employeeId)->exists();
            if (! $exists) {
                throw new ApiException(404, 'Employee not found');
            }

            return $this->respond($this->ledger->forEmployee($u->companyId, $employeeId, $y, $m));
        }

        $rows = $this->ledger->forCompany($u->companyId, $y, $m);
        $sum = fn (string $k) => round(array_sum(array_map(fn ($l) => $l[$k] ?? 0, $rows)), 2);

        return $this->respond([
            'year' => $y, 'month' => $m, 'employees' => $rows,
            'totals' => [
                'totalEarnings' => $sum('totalEarnings'), 'totalDeductions' => $sum('totalDeductions'), 'netPayable' => $sum('netPayable'),
            ],
        ]);
    }
}
