<?php

namespace App\Models;

use App\Casts\MoneyCast;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `esd_ledger` (Prisma model EsdLedgerEntry). Payroll module. */
class EsdLedgerEntry extends BaseModel
{
    protected $table = 'esd_ledger';

    const UPDATED_AT = null;

    protected $casts = [
        'amount' => MoneyCast::class,
        'balance_after' => MoneyCast::class,
        'year' => 'integer',
        'month' => 'integer',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
