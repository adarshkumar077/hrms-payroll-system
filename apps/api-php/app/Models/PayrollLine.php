<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `payroll_lines` (Prisma model PayrollLine). */
class PayrollLine extends BaseModel
{
    protected $table = 'payroll_lines';

    protected $casts = [
        'earnings_json' => 'array',
        'deductions_json' => 'array',
        'gross_earnings' => \App\Casts\MoneyCast::class,
        'total_deductions' => \App\Casts\MoneyCast::class,
        'net_pay' => \App\Casts\MoneyCast::class,
        'attendance_days' => 'float',
        'lop_days' => 'float',
        'paid_at' => 'datetime',
        'paid_amount' => \App\Casts\MoneyCast::class,
        'employer_pf_eps' => \App\Casts\MoneyCast::class,
        'employer_pf_epf' => \App\Casts\MoneyCast::class,
        'employer_esi' => \App\Casts\MoneyCast::class,
        'statutory_json' => 'array',
    ];

    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
