<?php

namespace App\Models;

use App\Casts\MoneyCast;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Table `loan_advances` (Prisma model LoanAdvance). Payroll module. */
class LoanAdvance extends BaseModel
{
    protected $table = 'loan_advances';

    protected $casts = [
        'amount' => MoneyCast::class,
        'interest_rate' => 'float',
        'tenure_months' => 'integer',
        'emi_amount' => MoneyCast::class,
        'outstanding' => MoneyCast::class,
        'approved_at' => 'datetime',
        'started_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function emis(): HasMany
    {
        return $this->hasMany(LoanEmiSchedule::class, 'loan_advance_id');
    }

    public function recoveries(): HasMany
    {
        return $this->hasMany(LoanRecoveryEntry::class, 'loan_advance_id');
    }
}
