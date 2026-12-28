<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `shift_assignments` (Prisma model ShiftAssignment). */
class ShiftAssignment extends BaseModel
{
    protected $table = 'shift_assignments';

    protected $casts = [
        'date' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'shift_id');
    }
}
