<?php

namespace App\Http\Requests\Company;

use App\Http\Requests\NestRequest;

/** UpdateSettingsBulkDto. */
class UpdateSettingsBulkRequest extends NestRequest
{
    protected function schema(): array
    {
        return ['settings' => ['obj']];
    }

    public function rawSettings(): object
    {
        $body = json_decode($this->getContent(), false);

        return is_object($body) && is_object($body->settings ?? null) ? $body->settings : new \stdClass;
    }
}
