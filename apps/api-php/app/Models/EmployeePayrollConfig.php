<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `employee_payroll_configs` (Prisma model EmployeePayrollConfig). */
class EmployeePayrollConfig extends BaseModel
{
    protected $table = 'employee_payroll_configs';

    protected $casts = [
        'gross_monthly' => \App\Casts\MoneyCast::class,
        'daily_salary' => \App\Casts\MoneyCast::class,
        'hourly_salary' => \App\Casts\MoneyCast::class,
        'effective_from' => 'datetime',
        'working_days' => 'integer',
        'config_json' => 'array',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
