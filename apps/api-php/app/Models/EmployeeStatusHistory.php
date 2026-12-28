<?php

namespace App\Models;

/** Table `employee_status_history` (Prisma model EmployeeStatusHistory). */
class EmployeeStatusHistory extends BaseModel
{
    protected $table = 'employee_status_history';

    const UPDATED_AT = null;

    protected $casts = [
        'effective_at' => 'datetime',
    ];
}
