<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Table `attendance_records` (Prisma model AttendanceRecord). */
class AttendanceRecord extends BaseModel
{
    protected $table = 'attendance_records';

    protected $casts = [
        'date' => 'datetime',
        'check_in_at' => 'datetime',
        'check_out_at' => 'datetime',
        'work_minutes' => 'integer',
        'overtime_minutes' => 'integer',
        'todays_earnings' => \App\Casts\MoneyCast::class,
        'is_late' => 'boolean',
        'late_minutes' => 'integer',
        'latitude' => 'float',
        'longitude' => 'float',
        'check_in_latitude' => 'float',
        'check_in_longitude' => 'float',
        'check_out_latitude' => 'float',
        'check_out_longitude' => 'float',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function punches(): HasMany
    {
        return $this->hasMany(AttendancePunch::class, 'record_id');
    }
}
