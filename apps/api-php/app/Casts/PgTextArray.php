<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/** PostgreSQL text[] <-> PHP string[] (Prisma `String[]`). */
class PgTextArray implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }
        $inner = substr((string) $value, 1, -1);
        if ($inner === '') {
            return [];
        }

        return array_map(
            fn ($v) => $v === null ? '' : stripcslashes($v),
            str_getcsv($inner, ',', '"', '\\')
        );
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        $items = array_map(
            fn ($v) => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v).'"',
            array_values((array) $value)
        );

        return '{'.implode(',', $items).'}';
    }
}
