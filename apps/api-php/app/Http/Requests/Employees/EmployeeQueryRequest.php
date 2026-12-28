<?php

namespace App\Http\Requests\Employees;

use App\Http\Requests\NestRequest;

/** EmployeeQueryDto (query string). */
class EmployeeQueryRequest extends NestRequest
{
    protected function schema(): array
    {
        return [
            'search' => ['opt', 'str'], 'department' => ['opt', 'str'], 'status' => ['opt', EmployeeSchemas::status()],
            'isActive' => ['opt', 'str'], 'page' => ['opt', 'str'], 'pageSize' => ['opt', 'str'],
        ];
    }
}
