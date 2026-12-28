<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Table `employee_salary_structures` (Prisma model EmployeeSalaryStructure). */
class EmployeeSalaryStructure extends BaseModel
{
    protected $table = 'employee_salary_structures';

    protected $casts = [
        'effective_from' => 'datetime',
        'ctc_annual' => \App\Casts\MoneyCast::class,
        'is_active' => 'boolean',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(EmployeeSalaryLine::class, 'structure_id');
    }
}
