<?php

namespace App\Http\Requests\Shifts;

use App\Http\Requests\NestRequest;

/** ShiftChangeRequestDto. */
class ShiftChangeRequestRequest extends NestRequest
{
    protected function schema(): array
    {
        return ['date' => ['date'], 'toShiftId' => ['str'], 'reason' => ['opt', 'str']];
    }
}
