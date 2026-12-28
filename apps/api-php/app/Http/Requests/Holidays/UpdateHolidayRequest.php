<?php

namespace App\Http\Requests\Holidays;

use App\Http\Requests\NestRequest;

class UpdateHolidayRequest extends NestRequest
{
    use HolidayFields;

    protected function schema(): array
    {
        return ['name' => ['opt', 'str'], 'date' => ['opt', 'date']] + $this->holidayFields();
    }
}
