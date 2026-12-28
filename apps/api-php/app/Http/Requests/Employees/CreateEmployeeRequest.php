<?php

namespace App\Http\Requests\Employees;

use App\Http\Requests\NestRequest;

/** CreateEmployeeDto. */
class CreateEmployeeRequest extends NestRequest
{
    protected function transform(array $data): array
    {
        return EmployeeSchemas::transformContacts($data);
    }

    protected function schema(): array
    {
        return [
            'employeeCode' => ['str'], 'firstName' => ['str'],
            'middleName' => ['opt', 'str'], 'lastName' => ['opt', 'str'], 'displayName' => ['opt', 'str'],
            'email' => [EmployeeSchemas::emailRule()],
            'mobile' => EmployeeSchemas::mobileRules(),
            'workEmail' => ['opt', 'email'], 'personalEmail' => ['opt', 'email'],
            'dateOfBirth' => ['opt', 'date'],
            'gender' => ['opt', 'in:Male|Female|Transgender'],
            'maritalStatus' => ['opt', 'str'], 'bloodGroup' => ['opt', 'str'],
            'status' => ['opt', EmployeeSchemas::status()],
            'joinedAt' => ['opt', 'date'], 'probationEndAt' => ['opt', 'date'],
            'department' => ['opt', 'str'], 'designation' => ['opt', 'str'], 'reportingToId' => ['opt', 'str'],
        ] + EmployeeSchemas::nestedBlocks() + [
            'createLogin' => ['opt', 'bool'],
            'username' => ['opt', 'str'],
            'password' => ['opt', 'str', 'minlen:8'],
            'confirmPassword' => ['opt', 'str'],
            'temporaryPassword' => ['opt', 'str', 'minlen:8'],
        ];
    }
}
