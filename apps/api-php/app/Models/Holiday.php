<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `holidays` (Prisma model Holiday). */
class Holiday extends BaseModel
{
    protected $table = 'holidays';

    protected $casts = [
        'date' => 'datetime',
        'is_optional' => 'boolean',
        'is_paid' => 'boolean',
        'repeat_yearly' => 'boolean',
        'departments' => \App\Casts\PgTextArray::class,
        'employee_ids' => \App\Casts\PgTextArray::class,
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
