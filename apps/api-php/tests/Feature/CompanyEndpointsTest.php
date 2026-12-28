<?php

namespace Tests\Feature;

use App\Models\CompanyPolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fixtures;
use Tests\TestCase;

class CompanyEndpointsTest extends TestCase
{
    use DatabaseTransactions;

    private function setup3(): array
    {
        $co = Fixtures::company(['legal_name' => 'Legal Co', 'email' => 'c@example.test']);

        return [$co, Fixtures::user($co, 'HR'), Fixtures::user($co, 'EMPLOYEE', Fixtures::employee($co)), Fixtures::user($co, 'ADMIN')];
    }

    public function test_get_company_roles(): void
    {
        [$co, $hr, $emp, $admin] = $this->setup3();
        $this->getJson('/api/v1/company', $this->authHeaders($hr))->assertOk()->assertJsonPath('id', $co->id)->assertJsonPath('legalName', 'Legal Co');
        $this->getJson('/api/v1/company', $this->authHeaders($admin))->assertOk();
        $this->getJson('/api/v1/company', $this->authHeaders($emp))->assertStatus(403)->assertJsonPath('message', 'Forbidden resource');
        $this->getJson('/api/v1/company')->assertStatus(401);
    }

    public function test_details_visible_to_employee_and_filtered_by_field_visibility(): void
    {
        [$co, $hr, $emp] = $this->setup3();
        DB::table('company_settings')->insert([
            ['id' => 'cs1', 'company_id' => $co->id, 'key' => 'company.field_visibility', 'value' => json_encode(['gstin' => false, 'phone' => true]),
                'group' => 'company_profile', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'cs2', 'company_id' => $co->id, 'key' => 'company.cin', 'value' => json_encode('U123'),
                'group' => 'company_profile', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $res = $this->getJson('/api/v1/company/details', $this->authHeaders($emp))->assertOk();
        $res->assertJsonPath('name', 'Test Co')->assertJsonPath('cin', 'U123')->assertJsonMissingPath('gstin');
        $this->assertSame([], $res->json('branches'));
        $this->assertStringContainsString('"socialLinks":{}', $res->getContent());
    }

    public function test_update_company_and_validation(): void
    {
        [$co, $hr, $emp, $admin] = $this->setup3();
        $this->putJson('/api/v1/company', ['name' => 'New Name', 'city' => 'Pune'], $this->authHeaders($hr))
            ->assertOk()->assertJsonPath('name', 'New Name')->assertJsonPath('city', 'Pune');
        $this->assertDatabaseHas('audit_logs', ['company_id' => $co->id, 'entity_type' => 'Company', 'action' => 'UPDATE']);
        $this->putJson('/api/v1/company', ['name' => 'X'], $this->authHeaders($admin))->assertStatus(403);
        $this->putJson('/api/v1/company', ['name' => 5, 'bogus' => 1], $this->authHeaders($hr))
            ->assertStatus(400)->assertJsonPath('message', 'property bogus should not exist, name must be shorter than or equal to 200 characters, name must be a string');
        $this->putJson('/api/v1/company/logo', ['logoUrl' => 'https://x/y.png'], $this->authHeaders($hr))->assertOk()->assertJsonPath('logoUrl', 'https://x/y.png');
        $this->putJson('/api/v1/company/logo', ['logoUrl' => 'z'], $this->authHeaders($emp))->assertStatus(403);
    }

    public function test_settings_crud_public_filter_and_bulk(): void
    {
        [$co, $hr, $emp] = $this->setup3();
        $h = $this->authHeaders($hr);
        $this->putJson('/api/v1/company/settings/office.work_start', ['value' => '09:00', 'group' => 'attendance'], $h)
            ->assertOk()->assertJsonPath('value', '09:00')->assertJsonPath('label', 'office.work_start')->assertJsonPath('group', 'attendance');
        $this->putJson('/api/v1/company/settings/attendance.qr_secret', ['value' => 's3cret', 'group' => 'attendance'], $h)->assertOk();
        $this->putJson('/api/v1/company/settings/x.obj', ['value' => new \stdClass, 'group' => 'finance'], $h)->assertOk();
        $this->assertStringContainsString('"value":{}', $this->getJson('/api/v1/company/settings?group=finance', $h)->getContent());
        $this->putJson('/api/v1/company/settings/office.work_start', ['value' => '09:30'], $h)->assertOk()->assertJsonPath('value', '09:30')->assertJsonPath('group', 'attendance');
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'CompanySetting', 'action' => 'CREATE']);
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'CompanySetting', 'action' => 'UPDATE']);

        $keys = array_column($this->getJson('/api/v1/company/settings', $h)->assertOk()->json(), 'key');
        $this->assertSame(['attendance.qr_secret', 'office.work_start', 'x.obj'], $keys);
        $this->getJson('/api/v1/company/settings', $this->authHeaders($emp))->assertStatus(403);

        $pub = array_column($this->getJson('/api/v1/company/settings/public', $this->authHeaders($emp))->assertOk()->json(), 'key');
        $this->assertSame(['office.work_start'], $pub);

        $this->putJson('/api/v1/company/settings', ['settings' => ['a.one' => 1, 'a.two' => ['x']]], $h)->assertOk()->assertJsonCount(2);
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'CompanySetting', 'action' => 'SETTINGS_CHANGE']);
        $this->putJson('/api/v1/company/settings', ['settings' => 'nope'], $h)->assertStatus(400)->assertJsonPath('message', 'settings must be an object');
        $this->putJson('/api/v1/company/settings/k', ['label' => 3, 'value' => 1], $h)->assertStatus(400);
    }

    public function test_policies(): void
    {
        [$co, $hr, $emp] = $this->setup3();
        CompanyPolicy::create(['company_id' => $co->id, 'code' => 'leave', 'title' => 'Leave']);
        CompanyPolicy::create(['company_id' => $co->id, 'code' => 'attendance', 'title' => 'Att']);
        $codes = array_column($this->getJson('/api/v1/company/policies', $this->authHeaders($emp))->assertOk()->json(), 'code');
        $this->assertSame(['attendance', 'leave'], $codes);
        $this->putJson('/api/v1/company/policies/leave', ['title' => 'Leave v2', 'isEnabled' => false], $this->authHeaders($hr))
            ->assertOk()->assertJsonPath('title', 'Leave v2')->assertJsonPath('version', 2)->assertJsonPath('isEnabled', false);
        $this->putJson('/api/v1/company/policies/nope', ['title' => 'x'], $this->authHeaders($hr))->assertStatus(404)->assertJsonPath('message', 'Policy not found');
        $this->putJson('/api/v1/company/policies/leave', ['title' => 'x'], $this->authHeaders($emp))->assertStatus(403);
        $this->putJson('/api/v1/company/policies/leave', ['isEnabled' => 'yes'], $this->authHeaders($hr))->assertStatus(400);
    }
}
