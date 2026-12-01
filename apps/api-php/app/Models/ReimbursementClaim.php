<?php

namespace App\Models;

use App\Casts\MoneyCast;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `reimbursement_claims` (Prisma model ReimbursementClaim). Payroll module. */
class ReimbursementClaim extends BaseModel
{
    protected $table = 'reimbursement_claims';

    protected $casts = [
        'amount' => MoneyCast::class,
        'hr_approved_at' => 'datetime',
        'ceo_approved_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
