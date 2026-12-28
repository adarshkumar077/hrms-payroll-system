<?php

namespace App\Http\Requests\Leave;

use App\Http\Requests\Attendance\NestDtoRequest;

class ReviewLeaveRequest extends NestDtoRequest
{
    protected function schema(): array
    {
        return [
            'status' => ['enum', 'values' => ['DRAFT', 'PENDING', 'APPROVED', 'REJECTED', 'CANCELLED', 'WITHDRAWN']],
            'comment' => ['string', 'optional' => true],
        ];
    }
}
