<?php

namespace Tests\Feature;

use App\Models\Holiday;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Fixtures;
use Tests\TestCase;

class HolidayEndpointsTest extends TestCase
{
    use DatabaseTransactions;

    private function ctx(): array
    {
        $co = Fixtures::company();

        return [$co, Fixtures::user($co, 'HR'), Fixtures::user($co, 'EMPLOYEE', Fixtures::employee($co)), Fixtures::user($co, 'SUPER_ADMIN')];
    }

    public function test_create_list_update_delete_with_audit(): void
    {
        [$co, $hr, $emp, $sa] = $this->ctx();
        $h = $this->authHeaders($hr);
        $res = $this->postJson('/api/v1/holidays', ['name' => 'Republic Day', 'date' => '2026-01-26', 'type' => 'NATIONAL'], $h)
            ->assertStatus(201)->assertJsonPath('name', 'Republic Day')->assertJsonPath('dayStatus', 'PH')
            ->assertJsonPath('isPaid', true)->assertJsonPath('date', '2026-01-26T00:00:00.000Z');
        $id = $res->json('id');
        $this->assertSame([], $res->json('departments'));

        $list = $this->getJson('/api/v1/holidays?year=2026', $h)->assertOk();
        $list->assertJsonCount(1)->assertJsonPath('0.date', '2026-01-26')->assertJsonPath('0.payment', 'Paid')
            ->assertJsonPath('0.statusLabel', 'Paid Holiday (PH)')->assertJsonPath('0.createdByName', $hr->display_name);
        $this->getJson('/api/v1/holidays?year=2026&month=2', $h)->assertJsonCount(0);
        $this->getJson('/api/v1/holidays?year=2026&paid=Unpaid', $h)->assertJsonCount(0);
        $this->getJson('/api/v1/holidays?year=2026&q=republic', $h)->assertJsonCount(1);
        $this->getJson('/api/v1/holidays?year=2025', $h)->assertJsonCount(0);

        $this->putJson("/api/v1/holidays/$id", ['isPaid' => false, 'name' => 'RD'], $h)->assertOk()->assertJsonPath('isPaid', false);
        $this->getJson('/api/v1/holidays?year=2026&paid=unpaid', $h)->assertJsonCount(1);

        $audit = $this->getJson('/api/v1/holidays/audit', $this->authHeaders($sa))->assertOk();
        $audit->assertJsonCount(2);
        $byAction = array_column($audit->json(), null, 'action');
        $this->assertSame('Republic Day', $byAction['UPDATE']['oldValue']['name']);
        $this->assertSame('RD', $byAction['UPDATE']['newValue']['name']);
        $this->assertNull($byAction['CREATE']['oldValue']);

        $this->deleteJson("/api/v1/holidays/$id", [], $h)->assertOk()->assertJsonPath('message', 'Holiday deleted');
        $this->deleteJson("/api/v1/holidays/$id", [], $h)->assertStatus(404)->assertJsonPath('message', 'Holiday not found');
    }

    public function test_roles_and_validation(): void
    {
        [$co, $hr, $emp, $sa] = $this->ctx();
        $this->postJson('/api/v1/holidays', ['name' => 'X', 'date' => '2026-01-01'], $this->authHeaders($emp))->assertStatus(403);
        $this->getJson('/api/v1/holidays', $this->authHeaders($emp))->assertStatus(403);
        $this->getJson('/api/v1/holidays/audit', $this->authHeaders($hr))->assertStatus(403);
        $this->postJson('/api/v1/holidays', ['name' => 'X', 'date' => 'not-a-date', 'type' => 'BAD', 'extra' => 1], $this->authHeaders($hr))
            ->assertStatus(400)
            ->assertJsonPath('message', 'property extra should not exist, date must be a valid ISO 8601 date string, type must be one of the following values: NATIONAL, FESTIVAL, OPTIONAL, COMPANY, OFFICE');
        $this->postJson('/api/v1/holidays', ['name' => 'X', 'date' => '2026-01-01', 'departments' => [1]], $this->authHeaders($hr))
            ->assertStatus(400)->assertJsonPath('message', 'each value in departments must be a string');
        $this->postJson('/api/v1/holidays', ['name' => 'Dup', 'date' => '2026-03-03'], $this->authHeaders($hr))->assertStatus(201);
        $this->postJson('/api/v1/holidays', ['name' => 'Dup', 'date' => '2026-03-03'], $this->authHeaders($hr))->assertStatus(409);
    }

    public function test_last_saturday_override_is_exclusive_per_month(): void
    {
        [$co, $hr] = $this->ctx();
        $h = $this->authHeaders($hr);
        $a = $this->postJson('/api/v1/holidays', ['name' => 'A', 'date' => '2026-01-31', 'lastSaturdayOverride' => true], $h)->json('id');
        $this->postJson('/api/v1/holidays', ['name' => 'B', 'date' => '2026-01-24', 'lastSaturdayOverride' => true], $h)->assertStatus(201);
        $this->assertNull(Holiday::find($a)->system_tag);
        $this->assertSame(1, Holiday::where('company_id', $co->id)->where('system_tag', 'LAST_SATURDAY_OVERRIDE')->count());
    }

    public function test_quick_upsert_and_import(): void
    {
        [$co, $hr] = $this->ctx();
        $h = $this->authHeaders($hr);
        $r = $this->postJson('/api/v1/holidays/quick', ['date' => '2026-05-01', 'status' => 'WORKING_DAY', 'title' => 'Work', 'payment' => 'Unpaid'], $h)
            ->assertStatus(201)->assertJsonPath('created', true)->assertJsonPath('holiday.systemTag', 'WORKING_DAY')
            ->assertJsonPath('holiday.isPaid', false)->assertJsonPath('message', 'Attendance entry saved successfully.');
        $this->postJson('/api/v1/holidays/quick', ['date' => '2026-05-01', 'status' => 'FESTIVAL', 'title' => 'Fest', 'payment' => 'Paid', 'repeat' => 'YEARLY'], $h)
            ->assertJsonPath('created', false)->assertJsonPath('holiday.id', $r->json('holiday.id'))->assertJsonPath('holiday.repeatYearly', true)
            ->assertJsonPath('holiday.type', 'FESTIVAL');
        // 2026-05-30 is the last Saturday of May
        $this->postJson('/api/v1/holidays/quick', ['date' => '2026-05-30', 'status' => 'WO', 'title' => 'WO', 'payment' => 'Paid'], $h)
            ->assertJsonPath('holiday.systemTag', 'LAST_SATURDAY_OVERRIDE');
        $this->postJson('/api/v1/holidays/quick', ['date' => '2026-05-01', 'status' => 'XX', 'title' => 'x', 'payment' => 'Paid'], $h)->assertStatus(400);
        $this->postJson('/api/v1/holidays/quick', ['date' => '2026-05-01', 'status' => 'PH', 'title' => '   ', 'payment' => 'Paid'], $h)
            ->assertStatus(400)->assertJsonPath('message', 'Title is required');

        $imp = $this->postJson('/api/v1/holidays/import', ['rows' => [
            ['date' => '2026-08-15', 'title' => 'Independence', 'status' => 'PH', 'payment' => 'Paid'],
            ['date' => '2026-10-02', 'title' => 'Gandhi', 'status' => 'PH', 'payment' => 'paid'],
        ]], $h)->assertStatus(201);
        $imp->assertJsonPath('imported', 2)->assertJsonPath('failed', 0);
        $this->postJson('/api/v1/holidays/import', ['rows' => []], $h)->assertStatus(400)->assertJsonPath('message', 'No rows to import');
        $this->postJson('/api/v1/holidays/import', ['rows' => [['date' => 'x']]], $h)->assertStatus(400);
    }

    public function test_employee_calendar_scoping(): void
    {
        [$co, $hr, $emp] = $this->ctx();
        $e = Fixtures::employee($co, ['department' => 'IT']);
        $other = Fixtures::employee($co, ['department' => 'HR']);
        $h = $this->authHeaders($hr);
        $this->postJson('/api/v1/holidays', ['name' => 'All', 'date' => '2026-02-02'], $h);
        $this->postJson('/api/v1/holidays', ['name' => 'IT only', 'date' => '2026-02-03', 'scope' => 'DEPARTMENT', 'departments' => ['IT']], $h);
        $this->postJson('/api/v1/holidays', ['name' => 'Person', 'date' => '2026-02-04', 'scope' => 'EMPLOYEES', 'employeeIds' => [$other->id]], $h);
        $r = $this->getJson("/api/v1/employees/{$e->id}/holidays?year=2026", $h)->assertOk();
        $this->assertSame(['All', 'IT only'], array_column($r->json('holidays'), 'name'));
        $r->assertJsonPath('weeklyOffDays', [0])->assertJsonPath('paidSaturday', true);
        $this->getJson("/api/v1/employees/{$other->id}/holidays?year=2026", $this->authHeaders($emp))->assertStatus(403);
        $this->getJson('/api/v1/employees/nope/holidays', $h)->assertStatus(404)->assertJsonPath('message', 'Employee not found');

        $mine = Fixtures::user($co, 'EMPLOYEE', $e);
        $this->getJson('/api/v1/me/holidays?year=2026', $this->authHeaders($mine))->assertOk()->assertJsonCount(2, 'holidays');
        $noEmp = Fixtures::user($co, 'HR');
        $this->getJson('/api/v1/me/holidays', $this->authHeaders($noEmp))->assertOk()->assertJsonPath('paidSaturday', false);
    }
}
