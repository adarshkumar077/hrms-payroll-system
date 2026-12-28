<?php

namespace App\Http\Requests\Shifts;

use App\Http\Requests\NestRequest;

/** ReviewShiftChangeDto. */
class ReviewShiftChangeRequest extends NestRequest
{
    protected function schema(): array
    {
        return ['status' => ['str'], 'reviewNote' => ['opt', 'str']];
    }
}
