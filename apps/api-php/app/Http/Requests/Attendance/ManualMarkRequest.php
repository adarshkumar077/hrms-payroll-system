<?php

namespace App\Http\Requests\Attendance;

class ManualMarkRequest extends NestDtoRequest
{
    protected function schema(): array
    {
        return [
            'employeeId' => ['string'],
            'punchType' => ['enum', 'values' => ['IN', 'OUT']],
            'method' => ['enum', 'optional' => true, 'values' => MarkAttendanceRequest::METHODS],
            'punchedAt' => ['date', 'optional' => true],
            'note' => ['string', 'optional' => true],
            'latitude' => ['number', 'optional' => true],
            'longitude' => ['number', 'optional' => true],
            'address' => ['string', 'optional' => true],
            'mapsUrl' => ['string', 'optional' => true],
        ];
    }
}
