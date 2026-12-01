<?php

namespace App\Http\Requests\Employees;

use App\Http\Requests\NestRequest;

/** UpdateEmployeeDto. */
class UpdateEmployeeRequest extends NestRequest
{
    protected function transform(array $data): array
    {
        return EmployeeSchemas::transformContacts($data);
    }

    protected function schema(): array
    {
        return [
            'employeeCode' => ['opt', 'str'], 'firstName' => ['opt', 'str'], 'middleName' => ['opt', 'str'],
            'lastName' => ['opt', 'str'], 'displayName' => ['opt', 'str'],
            'email' => ['ifdef', EmployeeSchemas::emailRule()],
            'mobile' => array_merge(['ifdef'], EmployeeSchemas::mobileRules()),
            'workEmail' => ['opt', 'email'], 'personalEmail' => ['opt', 'email'],
            'dateOfBirth' => ['opt', 'date'],
            'gender' => ['opt', 'in:Male|Female|Transgender'],
            'maritalStatus' => ['opt', 'str'], 'bloodGroup' => ['opt', 'str'], 'photoUrl' => ['opt', 'str'],
            'joinedAt' => ['opt', 'date'], 'probationEndAt' => ['opt', 'date'], 'confirmationAt' => ['opt', 'date'],
            'department' => ['opt', 'str'], 'designation' => ['opt', 'str'], 'reportingToId' => ['opt', 'str'],
        ] + EmployeeSchemas::nestedBlocks();
    }
}
