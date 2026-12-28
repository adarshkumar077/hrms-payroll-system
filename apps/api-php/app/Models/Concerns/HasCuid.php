<?php

namespace App\Models\Concerns;

use App\Support\Cuid;

trait HasCuid
{
    public static function bootHasCuid(): void
    {
        static::creating(function ($model) {
            if (empty($model->{$model->getKeyName()})) {
                $model->{$model->getKeyName()} = Cuid::generate();
            }
        });
    }

    public function initializeHasCuid(): void
    {
        $this->incrementing = false;
        $this->keyType = 'string';
    }
}
