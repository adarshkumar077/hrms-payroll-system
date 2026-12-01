<?php

namespace Tests\Feature;

use App\Models\Shift;
use App\Models\ShiftAssignment;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Fixtures;
use Tests\TestCase;

class ShiftEndpointsTest extends TestCase
{
    use DatabaseTransactions;

    private function ctx(): array
    {
        $co = Fixtures::company();
        $e = Fixtures::employee($co);

        return [$co, Fixtures::user($co, 'HR'), Fixtures::user($co, 'EMPLOYEE', $e), $e, Fixtures::user($co, 'ADMIN', Fixtures::employee($co))];
    }

    public function test_create_update_list_roles_and_validation(): void
    {
        [$co, $hr, $emp, $e, $admin] = $this->ctx();
        $h = $this->authHeaders($hr);
        $r = $this->postJson('/api/v1/shifts', ['code' => 'NIGHT', 'name' => 'Night', 'startTime' => '22:00', 'endTime' => '06:00', 'isOvernight' => true], $h)
            ->assertStatus(201)->assertJsonPath('breakMinutes', 0)->assertJsonPath('isActive', true)->assertJsonPath('graceMinutes', null);
        $id = $r->json('id');
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'Shift', 'action' => 'CREATE']);
        $this->putJson("/api/v1/shifts/$id", ['name' => 'Night 2', 'graceMinutes' => 10, 'isActive' => false], $h)
            ->assertOk()->assertJsonPath('name', 'Night 2')->assertJsonPath('graceMinutes', 10)->assertJsonPath('isActive', false);
        $this->postJson('/api/v1/shifts', ['code' => 'A', 'name' => 'A', 'startTime' => '1', 'endTime' => '2'], $h)->assertStatus(201);
        $this->assertSame(['A', 'NIGHT'], array_column($this->getJson('/api/v1/shifts', $this->authHeaders($admin))->assertOk()->json(), 'code'));
        $this->putJson('/api/v1/shifts/nope', ['name' => 'x'], $h)->assertStatus(404)->assertJsonPath('message', 'Shift not found');

        $this->postJson('/api/v1/shifts', ['code' => 'B', 'name' => 'B', 'startTime' => '1', 'endTime' => '2'], $this->authHeaders($admin))->assertStatus(403);
        $this->getJson('/api/v1/shifts', $this->authHeaders($emp))->assertStatus(403);
        $this->postJson('/api/v1/shifts', ['code' => '', 'name' => 5, 'startTime' => '1', 'endTime' => '2', 'breakMinutes' => 1.5], $h)
            ->assertStatus(400)->assertJsonPath('message', 'code must be longer than or equal to 1 characters, name must be a string, breakMinutes must be an integer number');
        $this->postJson('/api/v1/shifts', ['code' => 'A', 'name' => 'A', 'startTime' => '1', 'endTime' => '2'], $h)->assertStatus(409);
    }

    public function test_seed_defaults_is_idempotent(): void
    {
        [$co, $hr, $emp, $e, $admin] = $this->ctx();
        $h = $this->authHeaders($hr);
        $this->postJson('/api/v1/shifts/seed-defaults', [], $h)->assertStatus(201)->assertJsonCount(3);
        $this->postJson('/api/v1/shifts/seed-defaults', [], $h)->assertJsonCount(3);
        $this->postJson('/api/v1/shifts/seed-defaults', [], $this->authHeaders($admin))->assertStatus(403);
    }

    public function test_assign_upserts_roster_and_bulk(): void
    {
        [$co, $hr, $emp, $e, $admin] = $this->ctx();
        $h = $this->authHeaders($hr);
        $a = Shift::create(['company_id' => $co->id, 'code' => 'A', 'name' => 'A', 'start_time' => '09:00', 'end_time' => '17:00']);
        $b = Shift::create(['company_id' => $co->id, 'code' => 'B', 'name' => 'B', 'start_time' => '14:00', 'end_time' => '22:00']);
        $this->postJson('/api/v1/shifts/assign', ['employeeId' => $e->id, 'shiftId' => $a->id, 'date' => '2026-06-01', 'notes' => 'n1'], $h)
            ->assertStatus(201)->assertJsonPath('shift.code', 'A')->assertJsonPath('employee.id', $e->id)->assertJsonPath('notes', 'n1');
        $this->postJson('/api/v1/shifts/assign', ['employeeId' => $e->id, 'shiftId' => $b->id, 'date' => '2026-06-01'], $h)
            ->assertStatus(201)->assertJsonPath('shift.code', 'B')->assertJsonPath('notes', 'n1');
        $this->assertSame(1, ShiftAssignment::where('employee_id', $e->id)->count());

        $e2 = Fixtures::employee($co, ['department' => 'IT']);
        $this->postJson('/api/v1/shifts/assign/bulk', ['shiftId' => $a->id, 'date' => '2026-06-02', 'employeeIds' => [$e->id, $e2->id]], $h)
            ->assertStatus(201)->assertJsonCount(2);

        $roster = $this->getJson('/api/v1/shifts/roster?from=2026-06-01&to=2026-06-02', $this->authHeaders($admin))->assertOk();
        $roster->assertJsonCount(3)->assertJsonPath('0.date', '2026-06-01T00:00:00.000Z')->assertJsonPath('0.employee.employeeCode', $e->employee_code);
        $this->assertArrayNotHasKey('email', $roster->json('0.employee'));
        $this->getJson('/api/v1/shifts/roster?from=2026-06-02&to=2026-06-02', $h)->assertJsonCount(2);

        $this->postJson('/api/v1/shifts/assign', ['employeeId' => $e->id, 'shiftId' => 'nope', 'date' => '2026-06-01'], $h)->assertStatus(404)->assertJsonPath('message', 'Shift not found');
        $this->postJson('/api/v1/shifts/assign', ['employeeId' => 'nope', 'shiftId' => $a->id, 'date' => '2026-06-01'], $h)->assertStatus(404)->assertJsonPath('message', 'Employee not found');
        $this->postJson('/api/v1/shifts/assign', ['employeeId' => $e->id, 'shiftId' => $a->id, 'date' => 'bad'], $h)->assertStatus(400)
            ->assertJsonPath('message', 'date must be a valid ISO 8601 date string');
        $this->postJson('/api/v1/shifts/assign', ['employeeId' => $e->id, 'shiftId' => $a->id, 'date' => '2026-06-01'], $this->authHeaders($admin))->assertStatus(403);
        $this->postJson('/api/v1/shifts/assign/bulk', ['shiftId' => $a->id, 'date' => '2026-06-01', 'employeeIds' => 'x'], $h)->assertStatus(400);
        // other company's employee is not assignable
        $foreign = Fixtures::employee(Fixtures::company());
        $this->postJson('/api/v1/shifts/assign', ['employeeId' => $foreign->id, 'shiftId' => $a->id, 'date' => '2026-06-01'], $h)->assertStatus(404);
    }

    public function test_my_shift_and_change_request_flow(): void
    {
        [$co, $hr, $emp, $e, $admin] = $this->ctx();
        $a = Shift::create(['company_id' => $co->id, 'code' => 'A', 'name' => 'A', 'start_time' => '09:00', 'end_time' => '17:00']);
        $b = Shift::create(['company_id' => $co->id, 'code' => 'B', 'name' => 'B', 'start_time' => '14:00', 'end_time' => '22:00']);
        $off = Shift::create(['company_id' => $co->id, 'code' => 'X', 'name' => 'X', 'start_time' => '1', 'end_time' => '2', 'is_active' => false]);
        $this->postJson('/api/v1/shifts/assign', ['employeeId' => $e->id, 'shiftId' => $a->id, 'date' => '2026-07-01'], $this->authHeaders($hr));

        $me = $this->authHeaders($emp);
        $this->getJson('/api/v1/me/shift?date=2026-07-01', $me)->assertOk()->assertJsonPath('shift.code', 'A');
        $none = $this->getJson('/api/v1/me/shift?date=2026-07-09', $me)->assertOk();
        $this->assertSame('', $none->getContent());
        $this->getJson('/api/v1/me/shift', $this->authHeaders($hr))->assertStatus(403)->assertJsonPath('message', 'No employee profile');

        $req = $this->postJson('/api/v1/me/shift-change', ['date' => '2026-07-01', 'toShiftId' => $b->id, 'reason' => 'doctor'], $me)
            ->assertStatus(201)->assertJsonPath('status', 'PENDING')->assertJsonPath('fromShift.code', 'A')->assertJsonPath('toShift.code', 'B');
        $this->postJson('/api/v1/me/shift-change', ['date' => '2026-07-01', 'toShiftId' => $off->id], $me)->assertStatus(404)->assertJsonPath('message', 'Target shift not found');
        $this->postJson('/api/v1/me/shift-change', ['date' => '2026-07-01'], $me)->assertStatus(400)->assertJsonPath('message', 'toShiftId must be a string');

        $this->getJson('/api/v1/shift-changes', $me)->assertStatus(403);
        $list = $this->getJson('/api/v1/shift-changes?status=PENDING', $this->authHeaders($admin))->assertOk()->assertJsonCount(1);
        $list->assertJsonPath('0.employee.employeeCode', $e->employee_code);
        $this->getJson('/api/v1/shift-changes?status=APPROVED', $this->authHeaders($admin))->assertJsonCount(0);
        $this->getJson('/api/v1/shift-changes?status=BOGUS', $this->authHeaders($admin))->assertStatus(400);

        $id = $req->json('id');
        $this->postJson("/api/v1/shift-changes/$id/review", ['status' => 'MAYBE'], $this->authHeaders($admin))->assertStatus(400)->assertJsonPath('message', 'Invalid status');
        $this->postJson("/api/v1/shift-changes/$id/review", ['status' => 'APPROVED', 'reviewNote' => 'ok'], $me)->assertStatus(403);
        $this->postJson("/api/v1/shift-changes/$id/review", ['status' => 'APPROVED', 'reviewNote' => 'ok'], $this->authHeaders($admin))
            ->assertStatus(201)->assertJsonPath('status', 'APPROVED')->assertJsonPath('toShift.code', 'B')->assertJsonPath('reviewNote', 'ok');
        $this->assertSame($b->id, ShiftAssignment::where('employee_id', $e->id)->first()->shift_id);
        $this->postJson("/api/v1/shift-changes/$id/review", ['status' => 'REJECTED'], $this->authHeaders($admin))->assertStatus(400)->assertJsonPath('message', 'Request already reviewed');
        $this->postJson('/api/v1/shift-changes/nope/review', ['status' => 'REJECTED'], $this->authHeaders($admin))->assertStatus(404)->assertJsonPath('message', 'Request not found');
    }
}
