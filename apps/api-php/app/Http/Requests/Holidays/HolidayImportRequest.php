<?php

namespace App\Http\Requests\Holidays;

use App\Http\Requests\NestRequest;

/** HolidayImportDto */
class HolidayImportRequest extends NestRequest
{
    protected function schema(): array
    {
        return ['rows' => ['arr', ['nestedEach' => [
            'date' => ['date'],
            'title' => ['str'],
            'status' => ['str'],
            'payment' => ['in:Paid|Unpaid|paid|unpaid'],
            'repeat' => ['opt', 'in:ONE_TIME|YEARLY|one_time|yearly'],
        ]]]];
    }
}
