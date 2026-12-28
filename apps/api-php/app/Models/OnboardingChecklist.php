<?php

namespace App\Models;

/** Table `onboarding_checklists` (Prisma model OnboardingChecklist). */
class OnboardingChecklist extends BaseModel
{
    protected $table = 'onboarding_checklists';

    protected $casts = [
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];
}
