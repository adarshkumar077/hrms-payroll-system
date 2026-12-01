<?php

namespace App\Http\Requests\Employees;

use App\Http\Requests\NestRequest;

/** ChangeUsernameDto. */
class ChangeUsernameRequest extends NestRequest
{
    protected function schema(): array
    {
        return ['username' => ['str', 'minlen:5']];
    }
}
