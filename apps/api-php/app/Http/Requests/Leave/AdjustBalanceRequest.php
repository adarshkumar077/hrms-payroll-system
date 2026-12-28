<?php

namespace App\Http\Requests\Leave;

use App\Http\Requests\Attendance\NestDtoRequest;

class AdjustBalanceRequest extends NestDtoRequest
{
    protected function schema(): array
    {
        return [
            'employeeId' => ['string'],
            'leaveTypeId' => ['string'],
            'days' => ['number'],
            'note' => ['string', 'optional' => true],
        ];
    }
}
