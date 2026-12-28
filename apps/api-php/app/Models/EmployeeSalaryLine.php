<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `employee_salary_lines` (Prisma model EmployeeSalaryLine). */
class EmployeeSalaryLine extends BaseModel
{
    protected $table = 'employee_salary_lines';

    public $timestamps = false;

    protected $casts = [
        'amount' => \App\Casts\MoneyCast::class,
    ];

    public function structure(): BelongsTo
    {
        return $this->belongsTo(EmployeeSalaryStructure::class, 'structure_id');
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(SalaryComponent::class, 'component_id');
    }
}
