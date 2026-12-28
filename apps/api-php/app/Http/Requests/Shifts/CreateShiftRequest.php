<?php

namespace App\Http\Requests\Shifts;

use App\Http\Requests\NestRequest;

/** CreateShiftDto. */
class CreateShiftRequest extends NestRequest
{
    protected function schema(): array
    {
        return [
            'code' => ['str', 'minlen:1'], 'name' => ['str'], 'startTime' => ['str'], 'endTime' => ['str'],
            'breakMinutes' => ['opt', 'int'], 'graceMinutes' => ['opt', 'int'], 'isOvernight' => ['opt', 'bool'],
            'overtimeAfterMinutes' => ['opt', 'int'],
        ];
    }
}
