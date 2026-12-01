<?php

namespace App\Models;

/** Table `company_policies` (Prisma model CompanyPolicy). */
class CompanyPolicy extends BaseModel
{
    protected $table = 'company_policies';

    protected $casts = [
        'is_enabled' => 'boolean',
        'version' => 'integer',
    ];
}
