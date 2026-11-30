<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `leave_balances` (Prisma model LeaveBalance). */
class LeaveBalance extends BaseModel
{
    protected $table = 'leave_balances';

    protected $casts = [
        'year' => 'integer',
        'opening' => 'float',
        'accrued' => 'float',
        'used' => 'float',
        'encashed' => 'float',
        'carried_forward' => 'float',
        'adjusted' => 'float',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'leave_type_id');
    }
}
