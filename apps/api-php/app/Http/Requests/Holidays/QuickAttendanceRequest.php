<?php

namespace App\Http\Requests\Holidays;

use App\Http\Requests\NestRequest;

/** QuickAttendanceDto */
class QuickAttendanceRequest extends NestRequest
{
    protected function schema(): array
    {
        return [
            'date' => ['date'],
            'status' => ['str', 'in:PH|WO|FESTIVAL|OFFICE|HD|WORK|PAID_HOLIDAY|WEEKLY_OFF|FESTIVAL_HOLIDAY|OFFICE_HOLIDAY|HALF_DAY|WORKING_DAY'],
            'title' => ['str'],
            'payment' => ['in:Paid|Unpaid|paid|unpaid'],
            'repeat' => ['opt', 'in:ONE_TIME|YEARLY|one_time|yearly'],
            'id' => ['opt', 'str'],
        ];
    }
}
