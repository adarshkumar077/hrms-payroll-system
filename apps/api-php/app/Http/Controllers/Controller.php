<?php

namespace App\Http\Controllers;

use App\Support\Money;
use Illuminate\Http\JsonResponse;

abstract class Controller
{
    /**
     * Equivalent of Nest's MoneySerializeInterceptor: every BigDecimal becomes a 2dp number,
     * models become camelCase Prisma-shaped arrays, dates become ISO-UTC. Always return API
     * payloads through this (or Money::serializeMoney) instead of response()->json().
     */
    protected function respond(mixed $data, int $status = 200): JsonResponse
    {
        return new JsonResponse(Money::serializeMoney($data), $status);
    }
}
