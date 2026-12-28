<?php

namespace App\Models;

/** Table `biometric_devices` (Prisma model BiometricDevice). */
class BiometricDevice extends BaseModel
{
    protected $table = 'biometric_devices';

    protected $casts = [
        'last_sync_at' => 'datetime',
        'is_online' => 'boolean',
    ];
}
