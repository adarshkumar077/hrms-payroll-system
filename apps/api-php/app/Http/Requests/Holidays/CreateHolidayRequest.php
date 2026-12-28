<?php

namespace App\Http\Requests\Holidays;

use App\Http\Requests\NestRequest;

class CreateHolidayRequest extends NestRequest
{
    use HolidayFields;

    protected function schema(): array
    {
        return ['name' => ['str'], 'date' => ['date']] + $this->holidayFields();
    }
}
