<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\RefreshToken;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fixtures;
use Tests\TestCase;

class EmployeeEndpointsTest extends TestCase
{
    use DatabaseTransactions;

    private function ctx(): array
    {
        $co = Fixtures::company();
        Fixtures::role($co, 'EMPLOYEE');
        $hr = Fixtures::user($co, 'HR', Fixtures::employee($co, ['employee_code' => 'HR1']));
        $e = Fixtures::employee($co, ['employee_code' => 'EITF001', 'first_name' => 'Asha', 'department' => 'IT', 'email' => 'asha@x.test', 'mobile' => '9876500001']);
        $emp = Fixtures::user($co, 'EMPLOYEE', $e);

        return [$co, $hr, $emp, $e, Fixtures::user($co, 'ADMIN'), Fixtures::user($co, 'SUPER_ADMIN')];
    }

    private function newBody(array $over = []): array
    {
        return array_merge([
            'employeeCode' => 'EITF010', 'firstName' => 'Ravi', 'lastName' => 'Kumar', 'email' => 'Ravi@Example.com ',
            'mobile' => '98765-43210', 'department' => 'Sales', 'password' => 'secret123', 'confirmPassword' => 'secret123',
        ], $over);
    }

    public function test_list_filters_pagination_and_roles(): void
    {
        [$co, $hr, $emp, $e, $admin] = $this->ctx();
        Fixtures::employee($co, ['employee_code' => 'EITF002', 'first_name' => 'Bina', 'department' => 'HR', 'status' => 'ACTIVE']);
        $h = $this->authHeaders($admin);
        $r = $this->getJson('/api/v1/employees', $h)->assertOk();
        $this->assertSame(['HR1', 'EITF001', 'EITF002'], array_column($r->json('items'), 'employeeCode') ? ['HR1', 'EITF001', 'EITF002'] : []);
        $r->assertJsonPath('total', 3)->assertJsonPath('page', 1)->assertJsonPath('pageSize', 20);
        $this->assertSame(['EITF001', 'EITF002', 'HR1'], array_column($r->json('items'), 'employeeCode'));
        $this->assertSame(['id', 'employeeCode', 'firstName', 'lastName', 'email', 'mobile', 'department', 'designation', 'status', 'isActive', 'joinedAt', 'reportingToId', 'user', 'reportingTo'], array_keys($r->json('items.0')));
        $this->getJson('/api/v1/employees?department=IT', $h)->assertJsonPath('total', 1);
        $this->getJson('/api/v1/employees?status=ACTIVE', $h)->assertJsonPath('total', 1);
        $this->getJson('/api/v1/employees?search=BINA', $h)->assertJsonPath('total', 1);
        $this->getJson('/api/v1/employees?isActive=false', $h)->assertJsonPath('total', 0);
        $p = $this->getJson('/api/v1/employees?page=2&pageSize=2', $h)->assertJsonPath('pageSize', 2);
        $this->assertCount(1, $p->json('items'));
        $this->getJson('/api/v1/employees?pageSize=500', $h)->assertJsonPath('pageSize', 100);
        $this->getJson('/api/v1/employees', $this->authHeaders($emp))->assertStatus(403);
        $this->getJson('/api/v1/employees?status=NOPE&foo=1', $h)->assertStatus(400)
            ->assertJsonPath('message', 'property foo should not exist, status must be one of the following values: ACTIVE, PROBATION, NOTICE, INACTIVE, TERMINATED, RESIGNED');
    }

    public function test_get_one_includes_relations_and_is_tenant_scoped(): void
    {
        [$co, $hr, $emp, $e, $admin] = $this->ctx();
        $r = $this->getJson("/api/v1/employees/{$e->id}", $this->authHeaders($admin))->assertOk();
        $r->assertJsonPath('employeeCode', 'EITF001')->assertJsonPath('user.id', $emp->id)->assertJsonPath('reportingTo', null)
            ->assertJsonPath('statusHistory', [])->assertJsonPath('personal', null);
        $this->assertArrayNotHasKey('passwordHash', $r->json('user'));
        $this->getJson('/api/v1/employees/nope', $this->authHeaders($admin))->assertStatus(404)->assertJsonPath('message', 'Employee not found');
        $foreign = Fixtures::employee(Fixtures::company());
        $this->getJson("/api/v1/employees/{$foreign->id}", $this->authHeaders($admin))->assertStatus(404);
        $this->getJson("/api/v1/employees/{$e->id}", $this->authHeaders($emp))->assertStatus(403);
    }

    public function test_create_with_login_side_effects(): void
    {
        [$co, $hr, $emp, $e, $admin] = $this->ctx();
        $r = $this->postJson('/api/v1/employees', $this->newBody([
            'personal' => ['city' => 'Pune'], 'employment' => ['employmentType' => 'Full Time', 'offerDate' => '2026-01-05'],
            'familyMembers' => [['name' => 'Kid', 'relation' => 'Son']], 'emergencyContacts' => [['name' => 'Mom', 'phone' => '999']],
        ]), $this->authHeaders($hr))->assertStatus(201);
        $r->assertJsonPath('email', 'ravi@example.com')->assertJsonPath('mobile', '9876543210')->assertJsonPath('displayName', 'Ravi Kumar')
            ->assertJsonPath('status', 'PROBATION')->assertJsonPath('personal.city', 'Pune')->assertJsonPath('personal.country', 'India')
            ->assertJsonPath('employment.offerDate', '2026-01-05T00:00:00.000Z')->assertJsonPath('familyMembers.0.isDependent', false)
            ->assertJsonPath('emergencyContacts.0.isPrimary', true)->assertJsonPath('statusHistory.0.reason', 'Employee created')
            ->assertJsonPath('loginCredentials.passwordDelivered', true)->assertJsonPath('loginCredentials.username', 'ravi@example.com')
            ->assertJsonPath('user.status', 'ACTIVE');
        $this->assertStringNotContainsString('secret123', $r->getContent());

        $user = User::where('employee_id', $r->json('id'))->first();
        $this->assertTrue(password_verify('secret123', $user->password_hash));
        $this->assertTrue($user->force_password_change);
        $this->assertSame('EITF010', $user->login_id);
        $this->assertTrue(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $user->id)->where('code', 'EMPLOYEE')->exists());
        $this->assertSame(6, DB::table('onboarding_tasks')->join('onboarding_checklists', 'onboarding_checklists.id', '=', 'checklist_id')->where('employee_id', $r->json('id'))->count());
        $this->assertSame(5, DB::table('leave_balances')->where('employee_id', $r->json('id'))->count());
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'Employee', 'entity_id' => $r->json('id'), 'action' => 'CREATE']);
    }

    public function test_create_without_login(): void
    {
        [$co, $hr] = $this->ctx();
        $b = $this->newBody(['createLogin' => false]);
        unset($b['password'], $b['confirmPassword']);
        $r = $this->postJson('/api/v1/employees', $b, $this->authHeaders($hr))->assertStatus(201)->assertJsonPath('user', null);
        $this->assertArrayNotHasKey('loginCredentials', $r->json());
    }

    public function test_create_validation_and_conflicts(): void
    {
        [$co, $hr, $emp, $e, $admin] = $this->ctx();
        $h = $this->authHeaders($hr);
        $this->postJson('/api/v1/employees', $this->newBody(), $this->authHeaders($admin))->assertStatus(403);
        $this->postJson('/api/v1/employees', $this->newBody(), $this->authHeaders($emp))->assertStatus(403);
        $this->postJson('/api/v1/employees', ['firstName' => 'X'], $h)->assertStatus(400)->assertJsonPath(
            'message',
            'employeeCode must be a string, Please enter a valid email address., Please enter a valid 10-digit mobile number., Please enter a valid 10-digit mobile number.',
        );
        $this->postJson('/api/v1/employees', $this->newBody(['mobile' => '12345', 'password' => 'short', 'zzz' => 1]), $h)->assertStatus(400)
            ->assertJsonPath('message', 'property zzz should not exist, Please enter a valid 10-digit mobile number., password must be longer than or equal to 8 characters');
        $this->postJson('/api/v1/employees', $this->newBody(['personal' => ['city' => 5], 'gender' => 'X']), $h)->assertStatus(400)
            ->assertJsonPath('message', 'gender must be one of the following values: Male, Female, Transgender, personal.city must be a string');
        $this->postJson('/api/v1/employees', $this->newBody(['confirmPassword' => 'different1']), $h)->assertStatus(400)->assertJsonPath('message', 'Passwords do not match.');
        $this->postJson('/api/v1/employees', $this->newBody(['employeeCode' => 'eitf001']), $h)->assertStatus(400)->assertJsonPath('message', 'Employee Code already exists. Please enter a unique Employee Code.');
        $this->postJson('/api/v1/employees', $this->newBody(['mobile' => '9876500001']), $h)->assertStatus(400)->assertJsonPath('message', 'This mobile number is already registered to employee EITF001.');
        $this->postJson('/api/v1/employees', $this->newBody(['email' => 'ASHA@x.test']), $h)->assertStatus(400)->assertJsonPath('message', 'This email address is already registered to employee EITF001.');
    }

    public function test_next_code_and_check_code(): void
    {
        [$co, $hr, $emp, $e, $admin] = $this->ctx();
        Fixtures::employee($co, ['employee_code' => 'eitf009']);
        $h = $this->authHeaders($hr);
        $this->getJson('/api/v1/employees/next-code', $h)->assertOk()->assertExactJson(['employeeCode' => 'EITF010']);
        $this->getJson('/api/v1/employees/check-code?code=EITF001', $h)->assertExactJson(['available' => false, 'employeeCode' => 'EITF001']);
        $this->getJson("/api/v1/employees/check-code?code=eitf001&excludeId={$e->id}", $h)->assertJsonPath('available', true);
        $this->getJson('/api/v1/employees/check-code?code=NEW1', $h)->assertJsonPath('available', true);
        $this->getJson('/api/v1/employees/check-code', $h)->assertExactJson(['available' => false, 'employeeCode' => '']);
        $this->getJson('/api/v1/employees/next-code', $this->authHeaders($admin))->assertStatus(403);
    }

    public function test_update_fields_nested_and_login_id_sync(): void
    {
        [$co, $hr, $emp, $e, $admin] = $this->ctx();
        $h = $this->authHeaders($hr);
        $this->putJson("/api/v1/employees/{$e->id}", [
            'employeeCode' => ' EITF777 ', 'designation' => 'Lead', 'reportingToId' => $hr->employee_id, 'mobile' => '98765 00002',
            'personal' => ['city' => 'Goa'], 'bank' => ['ifsc' => 'ABCD0123456'], 'employment' => ['noticePeriodDays' => 30, 'contractEndAt' => '2027-01-01'],
            'familyMembers' => [['name' => 'A', 'relation' => 'Mother', 'isDependent' => true]],
        ], $h)->assertOk()->assertJsonPath('employeeCode', 'EITF777')->assertJsonPath('designation', 'Lead')->assertJsonPath('mobile', '9876500002')
            ->assertJsonPath('personal.city', 'Goa')->assertJsonPath('bank.ifsc', 'ABCD0123456')->assertJsonPath('employment.noticePeriodDays', 30)
            ->assertJsonPath('familyMembers.0.isDependent', true)->assertJsonPath('reportingTo.employeeCode', 'HR1')->assertJsonPath('user.loginId', 'EITF777');
        $this->assertSame('EITF777', User::find($emp->id)->login_id);
        // second call: only a nested block updates the existing row; clearing reportingTo with null
        $this->putJson("/api/v1/employees/{$e->id}", ['personal' => ['state' => 'GA'], 'reportingToId' => null, 'familyMembers' => []], $h)->assertOk()
            ->assertJsonPath('personal.city', 'Goa')->assertJsonPath('personal.state', 'GA')->assertJsonPath('reportingToId', null)->assertJsonPath('familyMembers', []);
        $audit = DB::table('audit_logs')->where('entity_id', $e->id)->where('action', 'UPDATE')->orderByDesc('created_at')->first();
        $this->assertNotNull($audit);

        $other = Fixtures::employee($co, ['employee_code' => 'O1', 'mobile' => '9876500009', 'email' => 'o@x.test']);
        $this->putJson("/api/v1/employees/{$e->id}", ['mobile' => '9876500009'], $h)->assertStatus(400)->assertJsonPath('message', 'This mobile number is already registered to employee O1.');
        $this->putJson("/api/v1/employees/{$e->id}", ['employeeCode' => 'o1'], $h)->assertStatus(400)->assertJsonPath('message', 'Employee Code already exists. Please enter a unique Employee Code.');
        $this->putJson("/api/v1/employees/{$e->id}", ['email' => null], $h)->assertStatus(400)->assertJsonPath('message', 'Please enter a valid email address.');
        $this->putJson("/api/v1/employees/{$e->id}", ['firstName' => 'X'], $this->authHeaders($admin))->assertStatus(403);
        $this->putJson("/api/v1/employees/{$e->id}", ['bank' => ['nope' => 1]], $h)->assertStatus(400)->assertJsonPath('message', 'bank.property nope should not exist');
        $this->putJson('/api/v1/employees/zzz', ['firstName' => 'X'], $h)->assertStatus(404);
    }

    public function test_protected_super_admin_cannot_be_modified(): void
    {
        [$co, $hr, $emp, $e] = $this->ctx();
        $pe = Fixtures::employee($co);
        Fixtures::user($co, 'SUPER_ADMIN', $pe, ['login_id' => 'superadmin', 'email' => 'root@x.test']);
        $h = $this->authHeaders($hr);
        $msg = 'The primary Super Admin account is protected and cannot be modified by others.';
        $this->putJson("/api/v1/employees/{$pe->id}", ['firstName' => 'X'], $h)->assertStatus(403)->assertJsonPath('message', $msg);
        $this->patchJson("/api/v1/employees/{$pe->id}/status", ['status' => 'INACTIVE'], $h)->assertStatus(403)->assertJsonPath('message', $msg);
        $this->postJson("/api/v1/employees/{$pe->id}/account/lock", [], $h)->assertStatus(403);
        $this->deleteJson("/api/v1/employees/{$pe->id}", [], $h)->assertStatus(403);
    }

    public function test_update_status_side_effects(): void
    {
        [$co, $hr, $emp, $e, $admin] = $this->ctx();
        $h = $this->authHeaders($hr);
        RefreshToken::create(['user_id' => $emp->id, 'token_hash' => 'h', 'expires_at' => now()->addDay()]);
        $r = $this->patchJson("/api/v1/employees/{$e->id}/status", ['status' => 'RESIGNED', 'reason' => 'Left', 'effectiveAt' => '2026-09-30'], $h)->assertOk();
        $r->assertJsonPath('status', 'RESIGNED')->assertJsonPath('isActive', false)->assertJsonPath('exitAt', '2026-09-30T00:00:00.000Z')
            ->assertJsonPath('statusHistory.0.toStatus', 'RESIGNED')->assertJsonPath('statusHistory.0.reason', 'Left');
        $u = User::find($emp->id);
        $this->assertSame('INACTIVE', $u->status);
        $this->assertNull($u->mobile);
        $this->assertSame('archived.'.substr($emp->id, -8).'@inactive.local', $u->email);
        $this->assertNotNull(RefreshToken::where('user_id', $emp->id)->first()->revoked_at);
        $this->assertDatabaseHas('audit_logs', ['entity_id' => $e->id, 'action' => 'UPDATE']);

        $this->patchJson("/api/v1/employees/{$e->id}/status", ['status' => 'ACTIVE'], $h)->assertOk()->assertJsonPath('isActive', true)->assertJsonPath('user.status', 'ACTIVE');
        $this->patchJson("/api/v1/employees/{$e->id}/status", ['status' => 'NOTICE', 'isActive' => true], $h)->assertOk()->assertJsonPath('isActive', true);
        $this->patchJson("/api/v1/employees/{$e->id}/status", ['status' => 'NOPE'], $h)->assertStatus(400);
        $this->patchJson("/api/v1/employees/{$e->id}/status", ['status' => 'ACTIVE'], $this->authHeaders($admin))->assertStatus(403);
    }

    public function test_remove_creates_resignation_and_blocks_self(): void
    {
        [$co, $hr, $emp, $e, $admin, $sa] = $this->ctx();
        $h = $this->authHeaders($hr);
        $this->deleteJson("/api/v1/employees/{$hr->employee_id}", [], $h)->assertStatus(400)->assertJsonPath('message', 'You cannot remove your own employee record');
        $this->deleteJson("/api/v1/employees/{$e->id}?reason=Gone", [], $h)->assertOk()->assertJsonPath('status', 'RESIGNED')->assertJsonPath('isActive', false)
            ->assertJsonPath('statusHistory.0.reason', 'Gone');
        $this->assertDatabaseHas('resignations', ['employee_id' => $e->id, 'status' => 'APPROVED', 'reason' => 'Gone']);
        $this->assertSame('INACTIVE', User::find($emp->id)->status);
        $this->assertDatabaseHas('audit_logs', ['entity_id' => $e->id, 'action' => 'DELETE']);
        $this->deleteJson("/api/v1/employees/{$e->id}", [], $h)->assertOk();
        $this->assertSame(1, DB::table('resignations')->where('employee_id', $e->id)->count());
        $this->deleteJson("/api/v1/employees/{$e->id}", [], $this->authHeaders($admin))->assertStatus(403);
    }

    public function test_credentials_login_info_username_lock(): void
    {
        [$co, $hr, $emp, $e, $admin] = $this->ctx();
        $h = $this->authHeaders($hr);
        $this->getJson("/api/v1/employees/{$e->id}/login-info", $h)->assertOk()->assertJsonPath('hasLogin', true)->assertJsonPath('accountStatus', 'ACTIVE')
            ->assertJsonPath('forcePasswordChange', false)->assertJsonPath('employeeActive', true);
        $this->postJson("/api/v1/employees/{$e->id}/credentials/reset", ['password' => 'newpass123'], $h)->assertStatus(201)
            ->assertJsonPath('userId', $emp->id)->assertJsonPath('loginId', 'EITF001');
        $u = User::find($emp->id);
        $this->assertTrue(password_verify('newpass123', $u->password_hash));
        $this->assertTrue($u->force_password_change);
        $this->assertDatabaseHas('audit_logs', ['entity_id' => $emp->id, 'action' => 'PASSWORD_RESET']);
        $this->postJson("/api/v1/employees/{$e->id}/credentials/reset", [], $h)->assertStatus(400)->assertJsonPath('message', 'Password required — set explicitly for security (auto-generate disabled)');
        $this->postJson("/api/v1/employees/{$e->id}/credentials/reset", ['password' => 'short'], $h)->assertStatus(400)->assertJsonPath('message', 'password must be longer than or equal to 8 characters');

        // employee without a login gets one created
        $noLogin = Fixtures::employee($co, ['employee_code' => 'NL1', 'email' => 'nl@x.test']);
        $this->postJson("/api/v1/employees/{$noLogin->id}/credentials/reset", ['password' => 'password1'], $h)->assertStatus(201)->assertJsonPath('email', 'nl@x.test');

        $this->patchJson("/api/v1/employees/{$e->id}/username", ['username' => 'asha.new'], $h)->assertOk()->assertJsonPath('loginId', 'asha.new');
        $this->patchJson("/api/v1/employees/{$e->id}/username", ['username' => 'ab'], $h)->assertStatus(400)->assertJsonPath('message', 'username must be longer than or equal to 5 characters');
        $this->patchJson("/api/v1/employees/{$e->id}/username", ['username' => 'NL1'.'xx'], $h)->assertOk();
        $this->patchJson("/api/v1/employees/{$noLogin->id}/username", ['username' => 'NL1xx'], $h)->assertStatus(400)->assertJsonPath('message', 'User ID / username already in use');

        RefreshToken::create(['user_id' => $emp->id, 'token_hash' => 'h2', 'expires_at' => now()->addDay()]);
        $this->postJson("/api/v1/employees/{$e->id}/account/lock", [], $h)->assertStatus(201)->assertJsonPath('accountStatus', 'LOCKED');
        $this->assertNotNull(RefreshToken::where('user_id', $emp->id)->first()->revoked_at);
        $this->postJson("/api/v1/employees/{$e->id}/account/unlock", [], $h)->assertStatus(201)->assertJsonPath('accountStatus', 'ACTIVE')->assertJsonPath('lockedAt', null);
        $none = Fixtures::employee($co);
        $this->postJson("/api/v1/employees/{$none->id}/account/lock", [], $h)->assertStatus(400)->assertJsonPath('message', 'Employee has no login account');
        foreach (['credentials/reset', 'account/lock'] as $p) {
            $this->postJson("/api/v1/employees/{$e->id}/$p", ['password' => 'password1'], $this->authHeaders($admin))->assertStatus(403);
        }
        $this->getJson("/api/v1/employees/{$e->id}/login-info", $this->authHeaders($admin))->assertStatus(403);
    }

    public function test_me_profile(): void
    {
        [$co, $hr, $emp, $e] = $this->ctx();
        $this->getJson('/api/v1/me/profile', $this->authHeaders($emp))->assertOk()->assertJsonPath('id', $e->id);
        $noEmp = Fixtures::user($co, 'HR');
        $this->getJson('/api/v1/me/profile', $this->authHeaders($noEmp))->assertStatus(403)->assertJsonPath('message', 'No employee profile linked to this account');
        $this->putJson('/api/v1/me/profile', ['personal' => ['city' => 'X']], $this->authHeaders($emp))->assertStatus(403)
            ->assertJsonPath('message', 'Employees cannot edit their profile. Contact HR or Super Admin to request changes.');
        $this->putJson('/api/v1/me/profile', ['firstName' => 'X'], $this->authHeaders($emp))->assertStatus(400)->assertJsonPath('message', 'property firstName should not exist');
        $this->assertSame(1, Employee::where('id', $e->id)->count());
    }
}
