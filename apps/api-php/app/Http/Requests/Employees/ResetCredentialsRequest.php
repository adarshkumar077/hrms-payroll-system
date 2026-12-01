<?php

namespace App\Http\Requests\Employees;

use App\Http\Requests\NestRequest;

/** ResetCredentialsDto. */
class ResetCredentialsRequest extends NestRequest
{
    protected function schema(): array
    {
        return ['username' => ['opt', 'str'], 'password' => ['opt', 'str', 'minlen:8'], 'generatePassword' => ['opt', 'bool']];
    }
}
