<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `company_settings` (Prisma model CompanySetting). */
class CompanySetting extends BaseModel
{
    protected $table = 'company_settings';

    protected $casts = [
        'value' => 'array',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
