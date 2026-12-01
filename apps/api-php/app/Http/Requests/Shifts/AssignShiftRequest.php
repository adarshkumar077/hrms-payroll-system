<?php

namespace App\Http\Requests\Shifts;

use App\Http\Requests\NestRequest;

/** AssignShiftDto. */
class AssignShiftRequest extends NestRequest
{
    protected function schema(): array
    {
        return ['employeeId' => ['str'], 'shiftId' => ['str'], 'date' => ['date'], 'notes' => ['opt', 'str']];
    }
}
