<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `employee_attendance_counters` (Prisma model EmployeeAttendanceCounter). */
class EmployeeAttendanceCounter extends BaseModel
{
    protected $table = 'employee_attendance_counters';

    const CREATED_AT = null;

    protected $casts = [
        'late_mark_count' => 'integer',
        'ulob_count' => 'integer',
        'window_start' => 'datetime',
        'window_end' => 'datetime',
        'last_reset_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
