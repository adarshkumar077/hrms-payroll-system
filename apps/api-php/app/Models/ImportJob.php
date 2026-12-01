<?php

namespace App\Models;

/** Table `import_jobs` (Prisma model ImportJob). */
class ImportJob extends BaseModel
{
    protected $table = 'import_jobs';

    const UPDATED_AT = null;

    protected $casts = [
        'dry_run' => 'boolean',
        'total_rows' => 'integer',
        'success_rows' => 'integer',
        'error_rows' => 'integer',
        'mapping_json' => 'array',
        'errorReport' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];
}
