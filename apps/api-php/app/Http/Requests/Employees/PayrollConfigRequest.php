<?php

namespace App\Http\Requests\Employees;

use App\Http\Requests\NestRequest;

/** PayrollConfigBodyDto (employees/dto/payroll-config.dto.ts). */
class PayrollConfigRequest extends NestRequest
{
    private function toggle(): array
    {
        return [
            'enabled' => ['opt', 'bool'], 'mode' => ['opt', 'in:percent|fixed|statutory'],
            'value' => ['opt', 'num'], 'amount' => ['opt', 'num'],
        ];
    }

    protected function schema(): array
    {
        $allowances = [
            'basic' => ['opt', 'num'], 'hra' => ['opt', 'num'], 'medical' => ['opt', 'num'], 'travel' => ['opt', 'num'],
            'internet' => ['opt', 'num'], 'overtime' => ['opt', 'num'], 'bonus' => ['opt', 'num'],
            'incentive' => ['opt', 'num'], 'special' => ['opt', 'num'],
            'custom' => ['opt', 'arr', ['nestedEach' => ['name' => ['str'], 'amount' => ['num', 'min:0']]]],
        ];
        $deductions = [
            'pf' => ['opt', ['nested' => $this->toggle()]],
            'tds' => ['opt', ['nested' => $this->toggle()]],
            'esi' => ['opt', ['nested' => $this->toggle()]],
            'esd' => ['opt', ['nested' => [
                'enabled' => ['opt', 'bool'], 'amount' => ['opt', 'num', 'min:0'], 'value' => ['opt', 'num'],
                'type' => ['opt', 'in:monthly|one_time|custom'], 'totalAmount' => ['opt', 'num', 'min:0'],
                'deductedToDate' => ['opt', 'num', 'min:0'],
            ]]],
            'professionalTax' => ['opt', ['nested' => $this->toggle()]],
            'custom' => ['opt', 'arr', ['nestedEach' => [
                'name' => ['str'], 'amount' => ['num', 'min:0'], 'description' => ['opt', 'str'],
            ]]],
        ];

        return [
            'grossMonthly' => ['num', 'min:0'],
            'dailySalary' => ['opt', 'num', 'min:0'],
            'hourlySalary' => ['opt', 'num', 'min:0'],
            'salaryType' => ['opt', 'in:MONTHLY|DAILY'],
            'effectiveFrom' => ['date'],
            'workingDays' => ['opt', 'num', 'min:1'],
            'allowances' => ['obj', ['nested' => $allowances]],
            'deductions' => ['obj', ['nested' => $deductions]],
            'taxRegime' => ['opt', 'in:NEW|OLD'],
            'oldRegimeDeclaredDeductions' => ['opt', 'num', 'min:0'],
            'ptState' => ['opt', 'in:NONE|MH|KA|WB|TN|TS|AP|GJ'],
        ];
    }
}
