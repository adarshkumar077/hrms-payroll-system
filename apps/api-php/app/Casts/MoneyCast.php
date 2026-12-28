<?php

namespace App\Casts;

use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/** DECIMAL(14,2) column <-> BigDecimal (null preserved). Writes round HALF_UP to 2dp. */
class MoneyCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?BigDecimal
    {
        return $value === null ? null : Money::money($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        $d = Money::toDbOrNull($value);

        return $d === null ? null : (string) $d;
    }
}
