<?php

namespace App\Models;

use App\Casts\MoneyCast;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `employee_tax_opening_balances` (Prisma model EmployeeTaxOpeningBalance). Payroll module. */
class EmployeeTaxOpeningBalance extends BaseModel
{
    protected $table = 'employee_tax_opening_balances';

    protected $casts = [
        'taxable_gross' => MoneyCast::class,
        'tds_deducted' => MoneyCast::class,
        'professional_tax' => MoneyCast::class,
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
