<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `leave_approval_steps` (Prisma model LeaveApprovalStep). */
class LeaveApprovalStep extends BaseModel
{
    protected $table = 'leave_approval_steps';

    const UPDATED_AT = null;

    protected $casts = [
        'step_order' => 'integer',
        'acted_at' => 'datetime',
    ];

    public function application(): BelongsTo
    {
        return $this->belongsTo(LeaveApplication::class, 'application_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'approver_id');
    }
}
