<?php

namespace App\Http\Requests\Attendance;

class CorrectAttendanceRequest extends NestDtoRequest
{
    public const STATUSES = ['P', 'A', 'L', 'HD', 'PL', 'ULOB', 'WO', 'H', 'PH', 'WFH', 'OD'];

    protected function schema(): array
    {
        return [
            'status' => ['enum', 'optional' => true, 'values' => self::STATUSES],
            // ISO date-time, or "HH:mm" on the record's date (company clock)
            'checkInAt' => ['date', 'optional' => true, 'allowTime' => true],
            'checkOutAt' => ['date', 'optional' => true, 'allowTime' => true],
            'correctionNote' => ['string', 'optional' => true],
            'note' => ['string', 'optional' => true],
            'method' => ['enum', 'optional' => true, 'values' => MarkAttendanceRequest::METHODS],
            'overtimeMinutes' => ['number', 'optional' => true],
            'todaysEarnings' => ['number', 'optional' => true],
            'isLate' => ['boolean', 'optional' => true],
            'lateMinutes' => ['number', 'optional' => true],
            'checkInAddress' => ['string', 'optional' => true],
            'checkOutAddress' => ['string', 'optional' => true],
            'checkInMapsUrl' => ['string', 'optional' => true],
            'checkOutMapsUrl' => ['string', 'optional' => true],
            'checkInSelfieUrl' => ['string', 'optional' => true],
            'checkOutSelfieUrl' => ['string', 'optional' => true],
            'checkOutSource' => ['string', 'optional' => true],
        ];
    }
}
