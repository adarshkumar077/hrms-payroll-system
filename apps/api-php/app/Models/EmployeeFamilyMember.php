<?php

namespace App\Models;

/** Table `employee_family_members` (Prisma model EmployeeFamilyMember). */
class EmployeeFamilyMember extends BaseModel
{
    protected $table = 'employee_family_members';

    protected $casts = [
        'date_of_birth' => 'datetime',
        'is_dependent' => 'boolean',
    ];
}
