<?php

namespace App\Models;

use App\Casts\MoneyCast;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `loan_recovery_entries` (Prisma model LoanRecoveryEntry). Payroll module. */
class LoanRecoveryEntry extends BaseModel
{
    protected $table = 'loan_recovery_entries';

    const UPDATED_AT = null;

    protected $casts = [
        'year' => 'integer',
        'month' => 'integer',
        'amount' => MoneyCast::class,
    ];

    public function loanAdvance(): BelongsTo
    {
        return $this->belongsTo(LoanAdvance::class, 'loan_advance_id');
    }
}
