<?php

namespace App\Http\Requests\Leave;

use App\Http\Requests\Attendance\NestDtoRequest;

class ApplyLeaveRequest extends NestDtoRequest
{
    protected function schema(): array
    {
        return [
            'leaveTypeId' => ['string'],
            'fromDate' => ['date'],
            'toDate' => ['date'],
            'isHalfDay' => ['boolean', 'optional' => true],
            'halfDaySession' => ['string', 'optional' => true],
            'reason' => ['string', 'optional' => true],
            'otherTypeNote' => ['string', 'optional' => true],
            'attachmentUrl' => ['string', 'optional' => true],
        ];
    }
}
