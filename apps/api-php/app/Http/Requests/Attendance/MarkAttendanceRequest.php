<?php

namespace App\Http\Requests\Attendance;

class MarkAttendanceRequest extends NestDtoRequest
{
    public const METHODS = ['MANUAL', 'QR', 'GPS', 'GEOFENCE', 'SELFIE', 'WEB', 'BIOMETRIC'];

    protected function schema(): array
    {
        return [
            'method' => ['enum', 'values' => self::METHODS],
            'punchType' => ['enum', 'optional' => true, 'values' => ['IN', 'OUT']],
            'latitude' => ['number', 'optional' => true],
            'longitude' => ['number', 'optional' => true],
            'accuracyM' => ['number', 'optional' => true],
            'qrPayload' => ['string', 'optional' => true],
            'selfieUrl' => ['string', 'optional' => true],
            'deviceInfo' => ['string', 'optional' => true],
            'address' => ['string', 'optional' => true],
            'mapsUrl' => ['string', 'optional' => true],
            'requireGps' => ['boolean', 'optional' => true],
            'punchedAt' => ['date', 'optional' => true],
        ];
    }
}
