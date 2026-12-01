<?php

namespace App\Http\Requests\Shifts;

use App\Http\Requests\NestRequest;

/** BulkAssignShiftDto. */
class BulkAssignShiftRequest extends NestRequest
{
    protected function schema(): array
    {
        return ['shiftId' => ['str'], 'date' => ['date'], 'employeeIds' => ['arr', 'strEach']];
    }
}
