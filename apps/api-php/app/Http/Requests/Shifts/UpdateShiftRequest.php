<?php

namespace App\Http\Requests\Shifts;

use App\Http\Requests\NestRequest;

/** UpdateShiftDto. */
class UpdateShiftRequest extends NestRequest
{
    protected function schema(): array
    {
        return [
            'name' => ['opt', 'str'], 'startTime' => ['opt', 'str'], 'endTime' => ['opt', 'str'],
            'breakMinutes' => ['opt', 'int'], 'graceMinutes' => ['opt', 'int'], 'isOvernight' => ['opt', 'bool'],
            'overtimeAfterMinutes' => ['opt', 'int'], 'isActive' => ['opt', 'bool'],
        ];
    }
}
