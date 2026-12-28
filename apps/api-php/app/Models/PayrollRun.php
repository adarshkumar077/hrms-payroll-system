<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Table `payroll_runs` (Prisma model PayrollRun). */
class PayrollRun extends BaseModel
{
    protected $table = 'payroll_runs';

    protected $casts = [
        'year' => 'integer',
        'month' => 'integer',
        'generated_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PayrollLine::class, 'payroll_run_id');
    }
}
