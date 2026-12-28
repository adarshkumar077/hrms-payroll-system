<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** Table `salary_templates` (Prisma model SalaryTemplate). Payroll module. */
class SalaryTemplate extends BaseModel
{
    protected $table = 'salary_templates';

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(SalaryTemplateLine::class, 'template_id');
    }
}
