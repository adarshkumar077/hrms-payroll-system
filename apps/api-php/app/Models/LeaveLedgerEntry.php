<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `leave_ledger` (Prisma model LeaveLedgerEntry). */
class LeaveLedgerEntry extends BaseModel
{
    protected $table = 'leave_ledger';

    const UPDATED_AT = null;

    protected $casts = [
        'days' => 'float',
        'balance_after' => 'float',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'leave_type_id');
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(LeaveApplication::class, 'application_id');
    }
}
