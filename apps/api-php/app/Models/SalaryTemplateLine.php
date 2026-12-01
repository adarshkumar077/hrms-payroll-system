<?php

namespace App\Models;

use App\Casts\MoneyCast;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `salary_template_lines` (Prisma model SalaryTemplateLine). Payroll module. */
class SalaryTemplateLine extends BaseModel
{
    protected $table = 'salary_template_lines';

    public $timestamps = false;

    protected $casts = [
        'amount' => MoneyCast::class,
        'percent_of_basic' => 'float',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(SalaryTemplate::class, 'template_id');
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(SalaryComponent::class, 'component_id');
    }
}
