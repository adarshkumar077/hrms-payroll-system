<?php

namespace App\Models;

use App\Casts\MoneyCast;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `salary_revisions` (Prisma model SalaryRevision). Payroll module. */
class SalaryRevision extends BaseModel
{
    protected $table = 'salary_revisions';

    const UPDATED_AT = null;

    protected $casts = [
        'effective_from' => 'datetime',
        'previous_ctc' => MoneyCast::class,
        'new_ctc' => MoneyCast::class,
        'snapshot' => 'array',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
