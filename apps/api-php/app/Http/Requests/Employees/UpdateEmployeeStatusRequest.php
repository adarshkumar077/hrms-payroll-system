<?php

namespace App\Http\Requests\Employees;

use App\Http\Requests\NestRequest;

/** UpdateEmployeeStatusDto. */
class UpdateEmployeeStatusRequest extends NestRequest
{
    protected function schema(): array
    {
        return [
            'status' => [EmployeeSchemas::status()],
            'reason' => ['opt', 'str'], 'effectiveAt' => ['opt', 'date'], 'isActive' => ['opt', 'bool'],
        ];
    }
}
