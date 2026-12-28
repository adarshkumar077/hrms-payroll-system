<?php

namespace App\Models;

/** Table `employee_emergency_contacts` (Prisma model EmployeeEmergencyContact). */
class EmployeeEmergencyContact extends BaseModel
{
    protected $table = 'employee_emergency_contacts';

    protected $casts = [
        'is_primary' => 'boolean',
    ];
}
