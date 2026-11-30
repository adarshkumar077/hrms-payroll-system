<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `attendance_punches` (Prisma model AttendancePunch). */
class AttendancePunch extends BaseModel
{
    protected $table = 'attendance_punches';

    const UPDATED_AT = null;

    protected $casts = [
        'punched_at' => 'datetime',
        'latitude' => 'float',
        'longitude' => 'float',
        'accuracy_m' => 'float',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function record(): BelongsTo
    {
        return $this->belongsTo(AttendanceRecord::class, 'record_id');
    }
}
