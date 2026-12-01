<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `audit_logs` (Prisma model AuditLog). */
class AuditLog extends BaseModel
{
    protected $table = 'audit_logs';

    const UPDATED_AT = null;

    protected $casts = [
        'metadata' => 'array',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
