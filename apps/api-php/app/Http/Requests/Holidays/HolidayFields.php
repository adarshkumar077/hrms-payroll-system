<?php

namespace App\Http\Requests\Holidays;

use App\Http\Requests\NestRequest;

/** Shared field rules of CreateHolidayDto / UpdateHolidayDto (holiday.dto.ts). */
trait HolidayFields
{
    /** @return array<string,array> */
    protected function holidayFields(): array
    {
        return [
            'type' => ['opt', 'in:NATIONAL|FESTIVAL|OPTIONAL|COMPANY|OFFICE'],
            'scope' => ['opt', 'in:ALL|DEPARTMENT|EMPLOYEES'],
            'isOptional' => ['opt', 'bool'],
            'isPaid' => ['opt', 'bool'],
            'lastSaturdayOverride' => ['opt', 'bool'],
            'repeatYearly' => ['opt', 'bool'],
            'dayStatus' => ['opt', 'str'],
            'departments' => ['opt', 'arr', 'strEach'],
            'employeeIds' => ['opt', 'arr', 'strEach'],
            'notes' => ['opt', 'str'],
        ];
    }
}
