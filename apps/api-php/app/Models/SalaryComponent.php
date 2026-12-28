<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `salary_components` (Prisma model SalaryComponent). */
class SalaryComponent extends BaseModel
{
    protected $table = 'salary_components';

    protected $casts = [
        'is_taxable' => 'boolean',
        'is_statutory' => 'boolean',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
