<?php

namespace App\Models;

/** Table `resignations` (Prisma model Resignation). */
class Resignation extends BaseModel
{
    protected $table = 'resignations';

    protected $casts = [
        'resigned_at' => 'datetime',
        'last_working_day' => 'datetime',
        'approved_at' => 'datetime',
        'notice_days' => 'integer',
        'exit_interview' => 'array',
    ];
}
