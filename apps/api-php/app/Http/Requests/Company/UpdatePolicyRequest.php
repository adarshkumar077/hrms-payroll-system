<?php

namespace App\Http\Requests\Company;

use App\Http\Requests\NestRequest;

/** UpdatePolicyDto. */
class UpdatePolicyRequest extends NestRequest
{
    protected function schema(): array
    {
        return [
            'title' => ['opt', 'str'], 'description' => ['opt', 'str'], 'content' => ['opt', 'str'],
            'isEnabled' => ['opt', 'bool'],
        ];
    }
}
