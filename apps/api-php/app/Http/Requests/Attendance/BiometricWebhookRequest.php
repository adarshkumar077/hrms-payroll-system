<?php

namespace App\Http\Requests\Attendance;

class BiometricWebhookRequest extends NestDtoRequest
{
    protected function schema(): array
    {
        return [
            'deviceCode' => ['string'],
            'employeeCode' => ['string'],
            'punchedAt' => ['date'],
            'secret' => ['string'],
            'punchType' => ['string', 'optional' => true],
        ];
    }
}
