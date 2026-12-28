<?php

namespace App\Http\Requests\Company;

use App\Http\Requests\NestRequest;

/** UpdateCompanyDto. */
class UpdateCompanyRequest extends NestRequest
{
    protected function schema(): array
    {
        $s = fn () => ['opt', 'str'];

        return [
            'name' => ['opt', 'str', 'maxlen:200'],
            'legalName' => $s(), 'registrationNo' => $s(), 'gstin' => $s(), 'pan' => $s(), 'email' => $s(),
            'phone' => $s(), 'website' => $s(), 'addressLine1' => $s(), 'addressLine2' => $s(), 'city' => $s(),
            'state' => $s(), 'country' => $s(), 'pincode' => $s(), 'timezone' => $s(), 'currency' => $s(),
            'logoUrl' => $s(),
        ];
    }
}
