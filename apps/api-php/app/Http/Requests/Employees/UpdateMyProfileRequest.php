<?php

namespace App\Http\Requests\Employees;

use App\Http\Requests\NestRequest;

/** UpdateMyProfileDto (employee self-service; the service always refuses). */
class UpdateMyProfileRequest extends NestRequest
{
    protected function schema(): array
    {
        return [
            'personalEmail' => ['opt', 'email'],
            'personal' => ['opt', ['nested' => EmployeeSchemas::personal()]],
            'emergencyContacts' => ['opt', 'arr', ['nestedEach' => EmployeeSchemas::emergencyContact()]],
        ];
    }
}
