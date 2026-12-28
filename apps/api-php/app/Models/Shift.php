<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Table `shifts` (Prisma model Shift). */
class Shift extends BaseModel
{
    protected $table = 'shifts';

    protected $casts = [
        'break_minutes' => 'integer',
        'grace_minutes' => 'integer',
        'is_overnight' => 'boolean',
        'overtime_after_minutes' => 'integer',
        'is_active' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(ShiftAssignment::class, 'shift_id');
    }
}
