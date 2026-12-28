<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `statutory_rule_sets` (Prisma model StatutoryRuleSet). */
class StatutoryRuleSet extends BaseModel
{
    protected $table = 'statutory_rule_sets';

    protected $casts = [
        'rules' => 'array',
        'verify_with_ca' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
