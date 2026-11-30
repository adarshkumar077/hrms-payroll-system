<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** Table `companies` (Prisma model Company). */
class Company extends BaseModel
{
    protected $table = 'companies';

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function settings(): HasMany
    {
        return $this->hasMany(CompanySetting::class, 'company_id');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'company_id');
    }

    public function roles(): HasMany
    {
        return $this->hasMany(Role::class, 'company_id');
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class, 'company_id');
    }

    public function holidays(): HasMany
    {
        return $this->hasMany(Holiday::class, 'company_id');
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class, 'company_id');
    }

    public function leaveTypes(): HasMany
    {
        return $this->hasMany(LeaveType::class, 'company_id');
    }

    public function payrollRuns(): HasMany
    {
        return $this->hasMany(PayrollRun::class, 'company_id');
    }

    public function statutoryRuleSets(): HasMany
    {
        return $this->hasMany(StatutoryRuleSet::class, 'company_id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'company_id');
    }
}
