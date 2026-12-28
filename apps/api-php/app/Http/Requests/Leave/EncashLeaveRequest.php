<?php

namespace App\Http\Requests\Leave;

use App\Http\Requests\Attendance\NestDtoRequest;

class EncashLeaveRequest extends NestDtoRequest
{
    protected function schema(): array
    {
        return [
            'leaveTypeId' => ['string'],
            'days' => ['number', 'min' => 0.5],
            'note' => ['string', 'optional' => true],
        ];
    }
}
