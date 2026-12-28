<?php

namespace App\Http\Requests\Company;

use App\Http\Requests\NestRequest;

/** UpsertSettingDto (`value` is @Allow: any JSON). */
class UpsertSettingRequest extends NestRequest
{
    protected function schema(): array
    {
        return ['label' => ['opt', 'str'], 'group' => ['opt', 'str'], 'value' => ['any']];
    }

    /** The `value` with JSON objects preserved (so `{}` stays an object). */
    public function rawValue(): mixed
    {
        $body = json_decode($this->getContent(), false);

        return is_object($body) && property_exists($body, 'value') ? $body->value : null;
    }
}
