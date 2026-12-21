<?php

namespace App\Services\Employees;

use App\Exceptions\ApiException;
use App\Models\Employee;
use App\Models\EmployeeBank;
use App\Models\EmployeeEmergencyContact;
use App\Models\EmployeeEmployment;
use App\Models\EmployeeFamilyMember;
use App\Models\EmployeeGovernment;
use App\Models\EmployeePersonal;
use App\Models\EmployeeStatusHistory;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\OnboardingChecklist;
use App\Models\OnboardingTask;
use App\Models\Resignation;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Holidays\HolidayService;
use App\Support\Audit;
use App\Support\AuthUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Port of apps/api/src/employees/employees.service.ts. */
final class EmployeeService
{
    public const EMPLOYEE_CODE_EXISTS_MSG = 'Employee Code already exists. Please enter a unique Employee Code.';

    private const PROTECTED_MSG = 'The primary Super Admin account is protected and cannot be modified by others.';

    private const PROTECTED_LOGIN_IDS = ['admin@eitf.in', 'superadmin'];

    private const PROTECTED_EMAILS = ['admin@eitf.in', 'superadmin@company.com'];

    private const PERSONAL_KEYS = [
        'nationality' => 'nationality', 'religion' => 'religion', 'fatherName' => 'father_name', 'motherName' => 'mother_name',
        'spouseName' => 'spouse_name', 'addressLine1' => 'address_line1', 'addressLine2' => 'address_line2', 'city' => 'city',
        'state' => 'state', 'country' => 'country', 'pincode' => 'pincode', 'permanentLine1' => 'permanent_line1',
        'permanentLine2' => 'permanent_line2', 'permanentCity' => 'permanent_city', 'permanentState' => 'permanent_state',
        'permanentCountry' => 'permanent_country', 'permanentPincode' => 'permanent_pincode',
    ];

    private const EMPLOYMENT_KEYS = [
        'employmentType' => 'employment_type', 'workLocation' => 'work_location', 'grade' => 'grade', 'band' => 'band',
        'costCenter' => 'cost_center', 'shiftCode' => 'shift_code', 'noticePeriodDays' => 'notice_period_days',
        'offerDate' => 'offer_date', 'contractEndAt' => 'contract_end_at', 'notes' => 'notes',
    ];

    private const BANK_KEYS = [
        'accountHolder' => 'account_holder', 'bankName' => 'bank_name', 'accountNumber' => 'account_number',
        'ifsc' => 'ifsc', 'branch' => 'branch', 'accountType' => 'account_type',
    ];

    private const GOVERNMENT_KEYS = [
        'aadhaarNumber' => 'aadhaar_number', 'panNumber' => 'pan_number', 'passportNumber' => 'passport_number',
        'uan' => 'uan', 'pfNumber' => 'pf_number', 'esicNumber' => 'esic_number',
    ];

    private const ONBOARDING_TASKS = [
        ['REGISTRATION', 'Employee registration complete', 1], ['DOCUMENTS', 'KYC / documents collected', 2],
        ['ACCOUNT', 'User account created', 3], ['WELCOME_EMAIL', 'Welcome email sent', 4],
        ['ASSET_ASSIGNMENT', 'Assets assigned', 5], ['TRAINING_ASSIGNMENT', 'Training assigned', 6],
    ];

    private function isHrOrCeo(AuthUser $u): bool
    {
        return $u->hasRole('SUPER_ADMIN', 'HR');
    }

    private function isProtected(?object $user): bool
    {
        if (! $user) {
            return false;
        }
        $login = strtolower(trim((string) ($user->login_id ?? '')));
        $email = strtolower(trim((string) ($user->email ?? '')));

        return ($login !== '' && in_array($login, self::PROTECTED_LOGIN_IDS, true))
            || ($email !== '' && in_array($email, self::PROTECTED_EMAILS, true));
    }

    private function assertNotProtected(?object $user): void
    {
        if ($this->isProtected($user)) {
            throw new ApiException(403, self::PROTECTED_MSG);
        }
    }

    private static function date(?string $s): ?CarbonImmutable
    {
        return $s ? HolidayService::parseDate($s) : null;
    }

    private static function iso(mixed $v): ?string
    {
        return $v === null ? null : CarbonImmutable::parse($v, 'UTC')->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    // ------------------------------------------------------------------ reads

    private function loadScoped(string $companyId, string $id): Employee
    {
        $e = Employee::where('id', $id)->where('company_id', $companyId)->with([
            'personal', 'employment', 'bank', 'government', 'familyMembers', 'emergencyContacts',
            'statusHistory' => fn ($q) => $q->orderByDesc('effective_at')->limit(20),
            'user', 'reportingTo',
        ])->first();
        if (! $e) {
            throw new ApiException(404, 'Employee not found');
        }

        return $e;
    }

    /** Prisma-shaped employee with includes (user / reportingTo are narrowed to Node's select). @return array<string,mixed> */
    public function view(Employee $e): array
    {
        $out = $e->toApi();
        $u = $e->user;
        $out['user'] = $u ? [
            'id' => $u->id, 'loginId' => $u->login_id, 'email' => $u->email, 'mobile' => $u->mobile, 'status' => $u->status,
            'lockedAt' => self::iso($u->locked_at), 'failedLoginAttempts' => $u->failed_login_attempts,
        ] : null;
        $r = $e->reportingTo;
        $out['reportingTo'] = $r ? ['id' => $r->id, 'employeeCode' => $r->employee_code, 'firstName' => $r->first_name, 'lastName' => $r->last_name] : null;

        return $out;
    }

    /** @return array<string,mixed> */
    private function scopedView(string $companyId, string $id): array
    {
        return $this->view($this->loadScoped($companyId, $id));
    }

    /** @param array<string,mixed> $q @return array<string,mixed> */
    public function list(string $companyId, array $q): array
    {
        $page = max(1, (int) (is_numeric($q['page'] ?? null) ? $q['page'] : 1));
        $pageSize = min(100, max(1, (int) (is_numeric($q['pageSize'] ?? null) ? $q['pageSize'] : 20)));
        $query = Employee::where('company_id', $companyId);
        if (! empty($q['department'])) {
            $query->where('department', $q['department']);
        }
        if (! empty($q['status'])) {
            $query->where('status', $q['status']);
        }
        if (($q['isActive'] ?? null) === 'true') {
            $query->where('is_active', true);
        }
        if (($q['isActive'] ?? null) === 'false') {
            $query->where('is_active', false);
        }
        if (! empty($q['search'])) {
            $like = '%'.trim($q['search']).'%';
            $query->where(function ($w) use ($like) {
                foreach (['employee_code', 'first_name', 'last_name', 'email', 'mobile', 'department', 'designation'] as $col) {
                    $w->orWhere($col, 'ilike', $like);
                }
            });
        }
        $total = (clone $query)->count();
        $rows = $query->with(['user:id,employee_id,status', 'reportingTo:id,employee_code,first_name,last_name'])
            ->orderBy('employee_code')->offset(($page - 1) * $pageSize)->limit($pageSize)
            ->get(['id', 'employee_code', 'first_name', 'last_name', 'email', 'mobile', 'department', 'designation', 'status', 'is_active', 'joined_at', 'reporting_to_id']);
        $items = $rows->map(fn (Employee $e) => [
            'id' => $e->id, 'employeeCode' => $e->employee_code, 'firstName' => $e->first_name, 'lastName' => $e->last_name,
            'email' => $e->email, 'mobile' => $e->mobile, 'department' => $e->department, 'designation' => $e->designation,
            'status' => $e->status, 'isActive' => $e->is_active, 'joinedAt' => self::iso($e->joined_at),
            'reportingToId' => $e->reporting_to_id,
            'user' => $e->user ? ['id' => $e->user->id, 'status' => $e->user->status] : null,
            'reportingTo' => $e->reportingTo ? [
                'id' => $e->reportingTo->id, 'employeeCode' => $e->reportingTo->employee_code,
                'firstName' => $e->reportingTo->first_name, 'lastName' => $e->reportingTo->last_name,
            ] : null,
        ])->all();

        return ['total' => $total, 'page' => $page, 'pageSize' => $pageSize, 'items' => $items];
    }

    /** @return array<string,mixed> */
    public function getById(string $companyId, string $id): array
    {
        return $this->scopedView($companyId, $id);
    }

    /** @return array<string,mixed> */
    public function getMe(AuthUser $user): array
    {
        if (! $user->employeeId) {
            throw new ApiException(403, 'No employee profile linked to this account');
        }

        return $this->scopedView($user->companyId, $user->employeeId);
    }

    /** @return array{employeeCode:string} */
    public function suggestNextCode(string $companyId): array
    {
        $codes = Employee::where('company_id', $companyId)->where('employee_code', 'ilike', 'EITF%')->pluck('employee_code');
        $next = 1;
        foreach ($codes as $code) {
            if (preg_match('/^EITF(\d+)$/i', $code, $m)) {
                $next = max($next, (int) $m[1] + 1);
            }
        }

        return ['employeeCode' => 'EITF'.str_pad((string) $next, 3, '0', STR_PAD_LEFT)];
    }

    /** @return array{available:bool,employeeCode:string} */
    public function isEmployeeCodeAvailable(string $companyId, string $employeeCode, ?string $excludeId = null): array
    {
        $code = trim($employeeCode);
        if ($code === '') {
            return ['available' => false, 'employeeCode' => $code];
        }
        $q = Employee::where('company_id', $companyId)->whereRaw('lower(employee_code) = lower(?)', [$code]);
        if ($excludeId) {
            $q->where('id', '!=', $excludeId);
        }

        return ['available' => ! $q->exists(), 'employeeCode' => $code];
    }

    private function assertCodeAvailable(string $companyId, string $code, ?string $excludeId = null): void
    {
        if (! $this->isEmployeeCodeAvailable($companyId, $code, $excludeId)['available']) {
            throw new ApiException(400, self::EMPLOYEE_CODE_EXISTS_MSG);
        }
    }

    /** Registered mobile / email must belong to one employee only. */
    private function assertContactsAvailable(string $companyId, ?string $mobile, ?string $email, ?string $excludeId = null): void
    {
        if ($mobile) {
            $q = Employee::where('company_id', $companyId)->where('mobile', $mobile);
            if ($excludeId) {
                $q->where('id', '!=', $excludeId);
            }
            if ($clash = $q->first(['employee_code'])) {
                throw new ApiException(400, "This mobile number is already registered to employee {$clash->employee_code}.");
            }
        }
        if ($email) {
            $q = Employee::where('company_id', $companyId)->whereRaw('lower(email) = lower(?)', [$email]);
            if ($excludeId) {
                $q->where('id', '!=', $excludeId);
            }
            if ($clash = $q->first(['employee_code'])) {
                throw new ApiException(400, "This email address is already registered to employee {$clash->employee_code}.");
            }
        }
    }

    private function assertLoginCredentialsAvailable(string $companyId, string $loginId, string $email, ?string $mobile): void
    {
        $loginId = trim($loginId);
        $email = trim($email);
        $mobile = $mobile ? trim($mobile) : null;
        $conflict = DB::table('users')->where('company_id', $companyId)->where(function ($w) use ($loginId, $email, $mobile) {
            $w->whereRaw('lower(login_id) = lower(?)', [$loginId])->orWhereRaw('lower(email) = lower(?)', [$email]);
            if ($mobile) {
                $w->orWhere('mobile', $mobile);
            }
        })->first();
        if (! $conflict) {
            return;
        }
        if ($conflict->login_id !== null && strtolower($conflict->login_id) === strtolower($loginId)) {
            throw new ApiException(400, "Employee Code \"$loginId\" is already used as a login ID. Choose a different Employee Code.");
        }
        if ($conflict->email !== null && strtolower($conflict->email) === strtolower($email)) {
            throw new ApiException(400, "Email or username \"$email\" is already registered. Use a different email or username.");
        }
        if ($mobile && $conflict->mobile === $mobile) {
            $owner = $conflict->employee_id ? DB::table('employees')->where('id', $conflict->employee_id)->value('employee_code') : null;
            throw new ApiException(400, $owner
                ? "Mobile number \"$mobile\" is already registered to $owner. Use a different mobile number."
                : "Mobile number \"$mobile\" is already registered. Use a different mobile number.");
        }
    }

    private function releaseInactiveUserContacts(string $userId): void
    {
        $u = DB::table('users')->where('id', $userId)->first(['id', 'email']);
        if (! $u) {
            return;
        }
        DB::table('users')->where('id', $userId)->update([
            'mobile' => null,
            'email' => $u->email ? 'archived.'.substr($u->id, -8).'@inactive.local' : null,
            'updated_at' => now('UTC'),
        ]);
    }

    private function revokeTokens(string $userId): void
    {
        DB::table('refresh_tokens')->where('user_id', $userId)->whereNull('revoked_at')->update(['revoked_at' => now('UTC')]);
    }

    // ----------------------------------------------------------------- create

    private function ensureDefaultLeaveBalances(string $companyId, string $employeeId): void
    {
        $year = (int) now('UTC')->format('Y');
        // Legacy EL is the PL bucket (rules §5): rename in place, keep balances.
        if (! LeaveType::where('company_id', $companyId)->where('code', 'PL')->exists()) {
            LeaveType::where('company_id', $companyId)->where('code', 'EL')->update(['code' => 'PL', 'name' => 'Paid Leave']);
        }
        $defs = [['CL', 'Casual Leave', 1], ['SL', 'Sick Leave', 2], ['PL', 'Paid Leave', 3], ['CO', 'Comp Off', 4], ['OTHER', 'Other', 99]];
        foreach ($defs as [$code, $name, $sort]) {
            $type = LeaveType::firstOrCreate(
                ['company_id' => $companyId, 'code' => $code],
                ['name' => $name, 'sort_order' => $sort, 'requires_approval' => true, 'is_paid' => true],
            );
            LeaveBalance::firstOrCreate(
                ['employee_id' => $employeeId, 'leave_type_id' => $type->id, 'year' => $year],
                ['company_id' => $companyId],
            );
        }
    }

    private function startOnboarding(string $companyId, string $employeeId, string $actorId, bool $hasUser): void
    {
        if (OnboardingChecklist::where('employee_id', $employeeId)->exists()) {
            return;
        }
        $checklist = OnboardingChecklist::create(['company_id' => $companyId, 'employee_id' => $employeeId]);
        foreach (self::ONBOARDING_TASKS as [$code, $title, $sort]) {
            $done = $code === 'REGISTRATION' || ($code === 'ACCOUNT' && $hasUser);
            OnboardingTask::create([
                'checklist_id' => $checklist->id, 'code' => $code, 'title' => $title, 'sort_order' => $sort,
                'status' => $done ? 'DONE' : 'PENDING',
                'completed_at' => $done ? now('UTC') : null,
                'completed_by' => $actorId,
                'note' => $code === 'WELCOME_EMAIL' ? 'Pending: send it from Onboarding when the employee should start using the portal' : null,
            ]);
        }
    }

    /** @param array<string,mixed> $dto @return array<string,mixed> */
    public function create(AuthUser $actor, array $dto): array
    {
        if (! $this->isHrOrCeo($actor)) {
            throw new ApiException(403, 'Only Super Admin or HR can add employees');
        }
        $companyId = $actor->companyId;
        $createLogin = ($dto['createLogin'] ?? true) !== false;
        $plain = $dto['password'] ?? $dto['temporaryPassword'] ?? null;
        $loginUsername = ! empty(trim($dto['username'] ?? '')) ? trim($dto['username'])
            : (trim($dto['email'] ?? '') !== '' ? trim($dto['email'])
            : (trim($dto['workEmail'] ?? '') !== '' ? trim($dto['workEmail']) : strtolower($dto['employeeCode']).'@eitf.local'));
        if (mb_strlen($loginUsername) < 5) {
            throw new ApiException(400, 'Username must be at least 5 characters.');
        }
        if ($createLogin) {
            if (! $plain || mb_strlen($plain) < 5) {
                throw new ApiException(400, 'Password is required (minimum 5 characters)');
            }
            if (empty($dto['confirmPassword']) || $dto['confirmPassword'] !== $plain) {
                throw new ApiException(400, 'Passwords do not match.');
            }
        }

        $this->assertCodeAvailable($companyId, trim($dto['employeeCode']));
        $this->assertContactsAvailable($companyId, $dto['mobile'], $dto['email']);
        if ($createLogin) {
            $this->assertLoginCredentialsAvailable($companyId, $dto['employeeCode'], $loginUsername, $dto['mobile']);
        }

        $status = $dto['status'] ?? 'PROBATION';
        $employee = DB::transaction(function () use ($dto, $actor, $companyId, $status, $createLogin, $plain, $loginUsername) {
            $e = Employee::create([
                'company_id' => $companyId,
                'employee_code' => $dto['employeeCode'],
                'first_name' => $dto['firstName'],
                'middle_name' => $dto['middleName'] ?? null,
                'last_name' => $dto['lastName'] ?? null,
                'display_name' => $dto['displayName'] ?? trim($dto['firstName'].' '.($dto['lastName'] ?? '')),
                'email' => $dto['email'],
                'mobile' => $dto['mobile'],
                'work_email' => $dto['workEmail'] ?? null,
                'personal_email' => $dto['personalEmail'] ?? null,
                'date_of_birth' => self::date($dto['dateOfBirth'] ?? null),
                'gender' => $dto['gender'] ?? null,
                'marital_status' => $dto['maritalStatus'] ?? null,
                'blood_group' => $dto['bloodGroup'] ?? null,
                'status' => $status,
                'joined_at' => self::date($dto['joinedAt'] ?? null) ?? CarbonImmutable::now('UTC'),
                'probation_end_at' => self::date($dto['probationEndAt'] ?? null),
                'department' => $dto['department'] ?? null,
                'designation' => $dto['designation'] ?? null,
                'reporting_to_id' => $dto['reportingToId'] ?? null,
            ]);
            $id = $e->id;
            EmployeePersonal::create(['employee_id' => $id] + $this->mapKeys($dto['personal'] ?? [], self::PERSONAL_KEYS));
            EmployeeEmployment::create(['employee_id' => $id] + $this->employmentAttrs($dto['employment'] ?? []));
            EmployeeBank::create(['employee_id' => $id] + $this->mapKeys($dto['bank'] ?? [], self::BANK_KEYS));
            EmployeeGovernment::create(['employee_id' => $id] + $this->mapKeys($dto['government'] ?? [], self::GOVERNMENT_KEYS));
            $this->replaceFamily($id, $dto['familyMembers'] ?? []);
            $this->replaceContacts($id, $dto['emergencyContacts'] ?? []);
            EmployeeStatusHistory::create([
                'employee_id' => $id, 'from_status' => null, 'to_status' => $status, 'reason' => 'Employee created', 'changed_by' => $actor->id,
            ]);

            if ($createLogin && $plain) {
                $role = Role::where('company_id', $companyId)->where('code', 'EMPLOYEE')->first();
                if (! $role) {
                    throw new ApiException(400, 'EMPLOYEE role missing — re-run seed');
                }
                $user = User::create([
                    'company_id' => $companyId, 'login_id' => $e->employee_code, 'email' => $loginUsername, 'mobile' => $dto['mobile'],
                    'password_hash' => password_hash($plain, PASSWORD_BCRYPT, ['cost' => 12]),
                    'display_name' => $e->display_name ?: $e->first_name, 'status' => 'ACTIVE', 'force_password_change' => true,
                    'failed_login_attempts' => 0, 'locked_at' => null, 'employee_id' => $id,
                ]);
                UserRole::create(['user_id' => $user->id, 'role_id' => $role->id]);
            }

            return $e;
        });

        try {
            Audit::log($companyId, 'CREATE', 'Employee', $employee->id, $actor->id, ['employeeCode' => $employee->employee_code]);
        } catch (\Throwable) {
        }
        try {
            DB::transaction(fn () => $this->startOnboarding($companyId, $employee->id, $actor->id, $createLogin && $plain));
        } catch (\Throwable) {
            // non-fatal: HR can start onboarding manually
        }
        try {
            DB::transaction(fn () => $this->ensureDefaultLeaveBalances($companyId, $employee->id));
        } catch (\Throwable) {
        }

        $saved = $this->scopedView($companyId, $employee->id);
        if (! $createLogin || ! $plain) {
            return $saved;
        }

        return $saved + ['loginCredentials' => [
            'employeeCode' => $saved['employeeCode'], 'loginId' => $saved['employeeCode'],
            'username' => $loginUsername, 'email' => $loginUsername, 'passwordDelivered' => true,
        ]];
    }

    /** @param array<string,mixed> $src @param array<string,string> $keys @return array<string,mixed> */
    private function mapKeys(array $src, array $keys): array
    {
        $out = [];
        foreach ($keys as $k => $col) {
            if (array_key_exists($k, $src)) {
                $out[$col] = $src[$k];
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $src @return array<string,mixed> */
    private function employmentAttrs(array $src): array
    {
        $out = $this->mapKeys($src, self::EMPLOYMENT_KEYS);
        foreach (['offer_date', 'contract_end_at'] as $c) {
            if (isset($out[$c])) {
                $out[$c] = self::date($out[$c]);
            } else {
                unset($out[$c]);
            }
        }

        return $out;
    }

    /** @param array<int,array<string,mixed>> $members */
    private function replaceFamily(string $employeeId, array $members): void
    {
        EmployeeFamilyMember::where('employee_id', $employeeId)->delete();
        foreach ($members as $m) {
            EmployeeFamilyMember::create([
                'employee_id' => $employeeId, 'name' => $m['name'], 'relation' => $m['relation'],
                'date_of_birth' => self::date($m['dateOfBirth'] ?? null), 'is_dependent' => $m['isDependent'] ?? false,
            ]);
        }
    }

    /** @param array<int,array<string,mixed>> $contacts */
    private function replaceContacts(string $employeeId, array $contacts): void
    {
        EmployeeEmergencyContact::where('employee_id', $employeeId)->delete();
        foreach ($contacts as $c) {
            EmployeeEmergencyContact::create([
                'employee_id' => $employeeId, 'name' => $c['name'], 'relation' => $c['relation'] ?? null, 'phone' => $c['phone'],
                'email' => $c['email'] ?? null, 'address' => $c['address'] ?? null, 'is_primary' => $c['isPrimary'] ?? true,
            ]);
        }
    }

    // ----------------------------------------------------------------- update

    /** @param array<string,mixed> $dto @return array<string,mixed> */
    public function update(AuthUser $actor, string $id, array $dto): array
    {
        if (! $this->isHrOrCeo($actor)) {
            throw new ApiException(403, 'Forbidden');
        }
        $companyId = $actor->companyId;
        $current = $this->loadScoped($companyId, $id);
        $this->assertNotProtected($current->user);
        $this->assertContactsAvailable(
            $companyId,
            isset($dto['mobile']) && $dto['mobile'] !== $current->mobile ? $dto['mobile'] : null,
            isset($dto['email']) && $dto['email'] !== $current->email ? $dto['email'] : null,
            $id,
        );

        $newCode = null;
        if (isset($dto['employeeCode'])) {
            $newCode = trim($dto['employeeCode']);
            if ($newCode === '') {
                throw new ApiException(400, 'Employee Code is required.');
            }
            if (strtolower($newCode) !== strtolower($current->employee_code)) {
                $this->assertCodeAvailable($companyId, $newCode, $id);
                $q = DB::table('users')->where('company_id', $companyId)->where('login_id', $newCode);
                if ($current->user) {
                    $q->where('id', '!=', $current->user->id);
                }
                if ($q->exists()) {
                    throw new ApiException(400, 'Employee Code is already used as another login ID.');
                }
            }
        }

        DB::transaction(function () use ($dto, $id, $current, $newCode) {
            $e = Employee::findOrFail($id);
            $map = [
                'firstName' => 'first_name', 'middleName' => 'middle_name', 'lastName' => 'last_name', 'displayName' => 'display_name',
                'email' => 'email', 'mobile' => 'mobile', 'workEmail' => 'work_email', 'personalEmail' => 'personal_email',
                'gender' => 'gender', 'maritalStatus' => 'marital_status', 'bloodGroup' => 'blood_group', 'photoUrl' => 'photo_url',
                'department' => 'department', 'designation' => 'designation',
            ];
            foreach ($map as $k => $col) {
                if (array_key_exists($k, $dto)) {
                    if ($dto[$k] === null && $k === 'firstName') {
                        throw new ApiException(400, 'Invalid request.');
                    }
                    $e->{$col} = $dto[$k];
                }
            }
            if ($newCode !== null) {
                $e->employee_code = $newCode;
            }
            foreach (['dateOfBirth' => 'date_of_birth', 'joinedAt' => 'joined_at', 'probationEndAt' => 'probation_end_at', 'confirmationAt' => 'confirmation_at'] as $k => $col) {
                if (! empty($dto[$k])) {
                    $e->{$col} = self::date($dto[$k]);
                }
            }
            if (array_key_exists('reportingToId', $dto)) {
                $e->reporting_to_id = $dto['reportingToId'];
            }
            $e->save();

            if ($current->user && $newCode !== null) {
                DB::table('users')->where('id', $current->user->id)->update(['login_id' => $newCode, 'updated_at' => now('UTC')]);
            }
            $this->upsertOne(EmployeePersonal::class, $id, $this->mapKeys($dto['personal'] ?? [], self::PERSONAL_KEYS));
            $this->upsertOne(EmployeeEmployment::class, $id, $this->employmentAttrs($dto['employment'] ?? []));
            $this->upsertOne(EmployeeBank::class, $id, $this->mapKeys($dto['bank'] ?? [], self::BANK_KEYS));
            $this->upsertOne(EmployeeGovernment::class, $id, $this->mapKeys($dto['government'] ?? [], self::GOVERNMENT_KEYS));
            if (array_key_exists('familyMembers', $dto) && $dto['familyMembers'] !== null) {
                $this->replaceFamily($id, $dto['familyMembers']);
            }
            if (array_key_exists('emergencyContacts', $dto) && $dto['emergencyContacts'] !== null) {
                $this->replaceContacts($id, $dto['emergencyContacts']);
            }
        });

        Audit::log($companyId, 'UPDATE', 'Employee', $id, $actor->id, ['fields' => array_keys($dto)]);

        return $this->scopedView($companyId, $id);
    }

    /** @param class-string<\App\Models\BaseModel> $model @param array<string,mixed> $attrs */
    private function upsertOne(string $model, string $employeeId, array $attrs): void
    {
        if (! $attrs) {
            return;
        }
        $row = $model::where('employee_id', $employeeId)->first();
        if ($row) {
            $row->fill($attrs)->save();
        } else {
            $model::create(['employee_id' => $employeeId] + $attrs);
        }
    }

    /** @param array<string,mixed> $dto */
    public function updateMyProfile(AuthUser $actor, array $dto): never
    {
        throw new ApiException(403, 'Employees cannot edit their profile. Contact HR or Super Admin to request changes.');
    }

    // ----------------------------------------------------------------- status

    /** @param array<string,mixed> $dto @return array<string,mixed> */
    public function updateStatus(AuthUser $actor, string $id, array $dto): array
    {
        if (! $this->isHrOrCeo($actor)) {
            throw new ApiException(403, 'Forbidden');
        }
        $companyId = $actor->companyId;
        $current = $this->loadScoped($companyId, $id);
        $this->assertNotProtected($current->user);

        $inactive = ['INACTIVE', 'TERMINATED', 'RESIGNED'];
        $exit = ['TERMINATED', 'RESIGNED'];
        $status = $dto['status'];
        $isActive = $dto['isActive'] ?? ! in_array($status, $inactive, true);

        DB::transaction(function () use ($id, $dto, $current, $actor, $status, $isActive, $exit) {
            $e = Employee::findOrFail($id);
            $e->status = $status;
            $e->is_active = $isActive;
            if (in_array($status, $exit, true)) {
                $e->exit_at = self::date($dto['effectiveAt'] ?? null) ?? CarbonImmutable::now('UTC');
            }
            $e->save();
            EmployeeStatusHistory::create([
                'employee_id' => $id, 'from_status' => $current->status, 'to_status' => $status, 'reason' => $dto['reason'] ?? null,
                'changed_by' => $actor->id, 'effective_at' => self::date($dto['effectiveAt'] ?? null) ?? CarbonImmutable::now('UTC'),
            ]);
            if ($current->user) {
                DB::table('users')->where('id', $current->user->id)->update(['status' => $isActive ? 'ACTIVE' : 'INACTIVE', 'updated_at' => now('UTC')]);
                if (! $isActive) {
                    $this->revokeTokens($current->user->id);
                }
            }
        });

        if (! $isActive && $current->user) {
            $this->releaseInactiveUserContacts($current->user->id);
        }
        Audit::log($companyId, 'UPDATE', 'Employee', $id, $actor->id, ['event' => 'status_change', 'from' => $current->status, 'to' => $status]);

        return $this->scopedView($companyId, $id);
    }

    /** Soft-remove: deactivate employee + disable login, revoke sessions. @return array<string,mixed> */
    public function remove(AuthUser $actor, string $id, ?string $reason = null): array
    {
        if (! $this->isHrOrCeo($actor)) {
            throw new ApiException(403, 'Only Super Admin or HR can remove employees');
        }
        $companyId = $actor->companyId;
        $current = $this->loadScoped($companyId, $id);
        if ($current->user && $this->isProtected($current->user)) {
            throw new ApiException(403, self::PROTECTED_MSG);
        }
        if (($current->user && $current->user->id === $actor->id) || $actor->employeeId === $id) {
            throw new ApiException(400, 'You cannot remove your own employee record');
        }
        if (! $current->is_active && $current->status === 'RESIGNED') {
            return $this->view($current);
        }
        $toStatus = $current->status === 'TERMINATED' ? 'TERMINATED' : 'RESIGNED';
        $why = $reason ?? 'Removed by Super Admin from active employee list';

        DB::transaction(function () use ($id, $current, $actor, $toStatus, $why) {
            $e = Employee::findOrFail($id);
            $e->status = $toStatus;
            $e->is_active = false;
            $e->exit_at = $current->exit_at ?? CarbonImmutable::now('UTC');
            $e->save();
            EmployeeStatusHistory::create([
                'employee_id' => $id, 'from_status' => $current->status, 'to_status' => $toStatus, 'reason' => $why,
                'changed_by' => $actor->id, 'effective_at' => CarbonImmutable::now('UTC'),
            ]);
            if ($current->user) {
                DB::table('users')->where('id', $current->user->id)->update(['status' => 'INACTIVE', 'updated_at' => now('UTC')]);
                $this->revokeTokens($current->user->id);
            }
        });
        if ($current->user) {
            $this->releaseInactiveUserContacts($current->user->id);
        }
        Audit::log($companyId, 'DELETE', 'Employee', $id, $actor->id, [
            'event' => 'employee_removed', 'from' => $current->status, 'to' => $toStatus, 'reason' => $why,
        ]);

        // Auto-create a Resignation record so the employee appears in Exit & F&F
        $exists = Resignation::where('employee_id', $id)->whereIn('status', ['PENDING', 'APPROVED'])->exists();
        if (! $exists) {
            $now = CarbonImmutable::now('UTC');
            Resignation::create([
                'company_id' => $companyId, 'employee_id' => $id, 'status' => 'APPROVED', 'last_working_day' => $now,
                'notice_days' => 0, 'reason' => $reason ?? 'Removed by HR/Super Admin from active employee list',
                'resigned_at' => $now, 'approved_by' => $actor->id, 'approved_at' => $now,
            ]);
        }

        return $this->scopedView($companyId, $id);
    }

    // ------------------------------------------------------------ credentials

    /** @param array<string,mixed> $opts @return array<string,mixed> */
    public function resetCredentials(AuthUser $actor, string $id, array $opts = []): array
    {
        if (! $this->isHrOrCeo($actor)) {
            throw new ApiException(403, 'Forbidden');
        }
        $companyId = $actor->companyId;
        $emp = $this->loadScoped($companyId, $id);
        $this->assertNotProtected($emp->user);
        $username = trim($opts['username'] ?? '') ?: ($emp->user?->email ?: ($emp->email ?: ($emp->work_email ?: strtolower($emp->employee_code).'@eitf.local')));

        $password = $opts['password'] ?? null;
        if (! $password) {
            throw new ApiException(400, 'Password required — set explicitly for security (auto-generate disabled)');
        }
        if (mb_strlen($password) < 5) {
            throw new ApiException(400, 'Password must be at least 5 characters');
        }
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        $user = $emp->user ? User::find($emp->user->id) : User::where('company_id', $companyId)->where('employee_id', $id)->first();
        $role = Role::where('company_id', $companyId)->where('code', 'EMPLOYEE')->first();
        if (! $role) {
            throw new ApiException(400, 'EMPLOYEE role missing');
        }
        if (! $user) {
            $user = User::create([
                'company_id' => $companyId, 'login_id' => $emp->employee_code, 'email' => $username, 'mobile' => $emp->mobile,
                'password_hash' => $hash, 'display_name' => $emp->display_name ?: trim($emp->first_name.' '.($emp->last_name ?? '')),
                'status' => 'ACTIVE', 'force_password_change' => true, 'employee_id' => $id, 'failed_login_attempts' => 0, 'locked_at' => null,
            ]);
            UserRole::create(['user_id' => $user->id, 'role_id' => $role->id]);
        } else {
            $user->fill([
                'login_id' => $emp->employee_code, 'email' => $username, 'password_hash' => $hash, 'status' => 'ACTIVE',
                'force_password_change' => true, 'failed_login_attempts' => 0, 'locked_at' => null, 'employee_id' => $id,
            ])->save();
        }
        $user = $user->refresh();
        Audit::log($companyId, 'PASSWORD_RESET', 'User', $user->id, $actor->id, ['event' => 'reset_credentials', 'employeeId' => $id]);

        return [
            'employeeId' => $id, 'employeeCode' => $emp->employee_code, 'loginId' => $user->login_id ?? $emp->employee_code,
            'username' => $user->login_id ?? $emp->employee_code, 'email' => $user->email, 'userId' => $user->id,
            'message' => 'Credentials reset. Deliver the new password to the employee through a secure channel.',
        ];
    }

    /** @return array<string,mixed> */
    public function getLoginInfo(AuthUser $actor, string $id): array
    {
        if (! $this->isHrOrCeo($actor)) {
            throw new ApiException(403, 'Forbidden');
        }
        $emp = $this->loadScoped($actor->companyId, $id);
        $user = $emp->user ? User::find($emp->user->id) : null;

        return [
            'employeeId' => $emp->id, 'employeeCode' => $emp->employee_code, 'hasLogin' => (bool) $user,
            'loginId' => $user?->login_id ?? $emp->employee_code, 'username' => $user?->login_id ?? $emp->employee_code,
            'email' => $user?->email, 'accountStatus' => $user?->status, 'lockedAt' => self::iso($user?->locked_at),
            'failedLoginAttempts' => $user?->failed_login_attempts ?? 0, 'forcePasswordChange' => $user?->force_password_change ?? false,
            'employeeActive' => $emp->is_active,
        ];
    }

    /** @return array<string,mixed> */
    public function changeUsername(AuthUser $actor, string $id, string $username): array
    {
        if (! $this->isHrOrCeo($actor)) {
            throw new ApiException(403, 'Forbidden');
        }
        $emp = $this->loadScoped($actor->companyId, $id);
        $this->assertNotProtected($emp->user);
        $next = trim($username);
        if ($next === '') {
            throw new ApiException(400, 'Username is required');
        }
        if (mb_strlen($next) < 5) {
            throw new ApiException(400, 'User ID must be at least 5 characters');
        }
        $q = DB::table('users')->where('company_id', $actor->companyId)->where(function ($w) use ($next) {
            $w->whereRaw('lower(login_id) = lower(?)', [$next])->orWhereRaw('lower(email) = lower(?)', [$next]);
        });
        if ($emp->user) {
            $q->where('id', '!=', $emp->user->id);
        }
        if ($q->exists()) {
            throw new ApiException(400, 'User ID / username already in use');
        }
        if (! $emp->user) {
            throw new ApiException(400, 'Employee has no login account yet');
        }
        $upd = ['login_id' => $next, 'updated_at' => now('UTC')];
        if (str_contains($next, '@')) {
            $upd['email'] = $next;
        }
        DB::table('users')->where('id', $emp->user->id)->update($upd);
        Audit::log($actor->companyId, 'UPDATE', 'User', $emp->user->id, $actor->id, ['event' => 'change_username', 'employeeId' => $id]);

        return $this->getLoginInfo($actor, $id);
    }

    /** @return array<string,mixed> */
    public function setAccountLock(AuthUser $actor, string $id, bool $locked): array
    {
        if (! $this->isHrOrCeo($actor)) {
            throw new ApiException(403, 'Forbidden');
        }
        $emp = $this->loadScoped($actor->companyId, $id);
        $this->assertNotProtected($emp->user);
        if (! $emp->user) {
            throw new ApiException(400, 'Employee has no login account');
        }
        DB::transaction(function () use ($emp, $locked) {
            DB::table('users')->where('id', $emp->user->id)->update($locked
                ? ['status' => 'LOCKED', 'locked_at' => now('UTC'), 'updated_at' => now('UTC')]
                : ['status' => 'ACTIVE', 'locked_at' => null, 'failed_login_attempts' => 0, 'updated_at' => now('UTC')]);
            if ($locked) {
                $this->revokeTokens($emp->user->id);
            }
        });
        Audit::log($actor->companyId, 'UPDATE', 'User', $emp->user->id, $actor->id, [
            'event' => $locked ? 'account_locked' : 'account_unlocked', 'employeeId' => $id,
        ]);

        return $this->getLoginInfo($actor, $id);
    }
}
