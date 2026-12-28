<?php

namespace App\Models;

/** Table `onboarding_tasks` (Prisma model OnboardingTask). */
class OnboardingTask extends BaseModel
{
    protected $table = 'onboarding_tasks';

    protected $casts = [
        'sort_order' => 'integer',
        'completed_at' => 'datetime',
    ];
}
