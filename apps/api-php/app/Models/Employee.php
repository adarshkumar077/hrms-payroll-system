<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Table `employees` (Prisma model Employee). */
class Employee extends BaseModel
{
    protected $table = 'employees';

    protected $casts = [
        'date_of_birth' => 'datetime',
        'is_active' => 'boolean',
        'joined_at' => 'datetime',
        'probation_end_at' => 'datetime',
        'confirmation_at' => 'datetime',
        'exit_at' => 'datetime',
        'old_regime_declared_deductions' => \App\Casts\MoneyCast::class,
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function reportingTo(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'reporting_to_id');
    }

    public function directReports(): HasMany
    {
        return $this->hasMany(Employee::class, 'reporting_to_id');
    }

    public function user(): HasOne
    {
        return $this->hasOne(User::class, 'employee_id');
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class, 'employee_id');
    }

    public function leaveBalances(): HasMany
    {
        return $this->hasMany(LeaveBalance::class, 'employee_id');
    }

    public function leaveApplications(): HasMany
    {
        return $this->hasMany(LeaveApplication::class, 'employee_id');
    }

    public function salaryStructures(): HasMany
    {
        return $this->hasMany(EmployeeSalaryStructure::class, 'employee_id');
    }

    public function payrollConfig(): HasOne
    {
        return $this->hasOne(EmployeePayrollConfig::class, 'employee_id');
    }

    public function payrollLines(): HasMany
    {
        return $this->hasMany(PayrollLine::class, 'employee_id');
    }

    public function shiftAssignments(): HasMany
    {
        return $this->hasMany(ShiftAssignment::class, 'employee_id');
    }

    public function personal(): HasOne
    {
        return $this->hasOne(EmployeePersonal::class, 'employee_id');
    }

    public function employment(): HasOne
    {
        return $this->hasOne(EmployeeEmployment::class, 'employee_id');
    }

    public function bank(): HasOne
    {
        return $this->hasOne(EmployeeBank::class, 'employee_id');
    }

    public function government(): HasOne
    {
        return $this->hasOne(EmployeeGovernment::class, 'employee_id');
    }

    public function familyMembers(): HasMany
    {
        return $this->hasMany(EmployeeFamilyMember::class, 'employee_id');
    }

    public function emergencyContacts(): HasMany
    {
        return $this->hasMany(EmployeeEmergencyContact::class, 'employee_id');
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(EmployeeStatusHistory::class, 'employee_id');
    }
}
