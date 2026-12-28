<?php

namespace Tests\Support;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;

/**
 * Shared test data builders. Use inside tests with DatabaseTransactions so nothing persists.
 *
 *   $co  = Fixtures::company();
 *   $hr  = Fixtures::user($co, 'HR');
 *   $emp = Fixtures::employee($co, ['employee_code' => 'E2']);
 *   $me  = Fixtures::user($co, 'EMPLOYEE', $emp);
 *   $this->getJson('/api/v1/employees', $this->authHeaders($hr))->assertOk();
 */
final class Fixtures
{
    public static function company(array $attrs = []): Company
    {
        return Company::create(array_merge(['name' => 'Test Co'], $attrs));
    }

    public static function role(Company $company, string $code): Role
    {
        return Role::firstOrCreate(
            ['company_id' => $company->id, 'code' => $code],
            ['name' => ucwords(strtolower(str_replace('_', ' ', $code)))],
        );
    }

    public static function employee(Company $company, array $attrs = []): Employee
    {
        static $n = 0;
        $n++;

        return Employee::create(array_merge([
            'company_id' => $company->id,
            'employee_code' => 'T'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'first_name' => 'Test'.$n,
            'joined_at' => '2026-01-01 00:00:00',
        ], $attrs));
    }

    /**
     * Mark every day of a month Present (no punches) for employees that have no row on that day,
     * so payroll tests start from full attendance (a past day with no entry counts as Absent).
     */
    public static function presentAllMonth(Company $company, Employee $employee, int $year, int $month): void
    {
        $days = (int) \Carbon\CarbonImmutable::create($year, $month, 1)->daysInMonth;
        for ($d = 1; $d <= $days; $d++) {
            $date = sprintf('%04d-%02d-%02d', $year, $month, $d);
            if (! \App\Models\AttendanceRecord::where('employee_id', $employee->id)->where('date', $date)->exists()) {
                \App\Models\AttendanceRecord::create(['company_id' => $company->id, 'employee_id' => $employee->id, 'date' => $date, 'status' => 'P']);
            }
        }
    }

    /** A login account with one role; pass an employee to link it (ESS users). */
    public static function user(Company $company, string $role = 'EMPLOYEE', ?Employee $employee = null, array $attrs = []): User
    {
        static $n = 0;
        $n++;
        $user = User::create(array_merge([
            'company_id' => $company->id,
            'login_id' => 'user'.$n,
            'email' => "user{$n}@example.test",
            'password_hash' => password_hash('Passw0rd!Test', PASSWORD_BCRYPT, ['cost' => 4]),
            'display_name' => "User {$n}",
            'status' => 'ACTIVE',
            'employee_id' => $employee?->id,
        ], $attrs));
        UserRole::create(['user_id' => $user->id, 'role_id' => self::role($company, $role)->id]);

        return $user;
    }
}
