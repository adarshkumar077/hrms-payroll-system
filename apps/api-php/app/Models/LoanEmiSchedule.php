<?php

namespace App\Models;

use App\Casts\MoneyCast;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `loan_emi_schedules` (Prisma model LoanEmiSchedule). Payroll module. */
class LoanEmiSchedule extends BaseModel
{
    protected $table = 'loan_emi_schedules';

    const UPDATED_AT = null;

    protected $casts = [
        'installment_no' => 'integer',
        'due_year' => 'integer',
        'due_month' => 'integer',
        'amount' => MoneyCast::class,
        'paid_at' => 'datetime',
    ];

    public function loanAdvance(): BelongsTo
    {
        return $this->belongsTo(LoanAdvance::class, 'loan_advance_id');
    }
}
