<?php

namespace App\Models;

/** Table `shift_change_requests` (Prisma model ShiftChangeRequest). */
class ShiftChangeRequest extends BaseModel
{
    protected $table = 'shift_change_requests';

    protected $casts = [
        'date' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function toShift(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Shift::class, 'to_shift_id');
    }

    public function fromShift(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Shift::class, 'from_shift_id');
    }

    public function employee(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
