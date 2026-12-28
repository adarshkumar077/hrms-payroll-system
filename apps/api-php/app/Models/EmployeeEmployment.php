<?php

namespace App\Models;

/** Table `employee_employment` (Prisma model EmployeeEmployment). */
class EmployeeEmployment extends BaseModel
{
    protected $table = 'employee_employment';

    protected $casts = [
        'notice_period_days' => 'integer',
        'offer_date' => 'datetime',
        'contract_end_at' => 'datetime',
    ];
}
