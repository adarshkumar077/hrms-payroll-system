<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Table `leave_applications` (Prisma model LeaveApplication). */
class LeaveApplication extends BaseModel
{
    protected $table = 'leave_applications';

    protected $casts = [
        'from_date' => 'datetime',
        'to_date' => 'datetime',
        'days' => 'float',
        'is_half_day' => 'boolean',
        'current_step' => 'integer',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'leave_type_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(LeaveApprovalStep::class, 'application_id');
    }

    public function ledger(): HasMany
    {
        return $this->hasMany(LeaveLedgerEntry::class, 'application_id');
    }
}
