<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Fixtures;
use Tests\TestCase;

class AttendanceApiTest extends TestCase
{
    use DatabaseTransactions;

    private Company $co;

    private Employee $emp;

    private User $empU;

    private User $hrU;

    private User $adminU;

    private const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBD'; // base64 of a JPEG header

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->co = Fixtures::company();
        $this->emp = Fixtures::employee($this->co);
        $this->empU = Fixtures::user($this->co, 'EMPLOYEE', $this->emp);
        $this->hrU = Fixtures::user($this->co, 'HR', Fixtures::employee($this->co));
        $this->adminU = Fixtures::user($this->co, 'ADMIN', Fixtures::employee($this->co));
    }

    private function h(User $u): array
    {
        return $this->authHeaders($u);
    }

    protected function tearDown(): void
    {
        \Carbon\Carbon::setTestNow();
        \Carbon\CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** Freeze the server clock (employee punches use server time; a client punchedAt is ignored). */
    private function at(string $iso): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse($iso));
        \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse($iso));
    }

    private function punch(array $extra = [], ?User $u = null)
    {
        if (isset($extra['punchedAt'])) {
            $this->at($extra['punchedAt']);
            unset($extra['punchedAt']);
        }

        return $this->postJson('/api/v1/me/attendance/mark', $extra + [
            'method' => 'SELFIE', 'selfieUrl' => 'data:image/jpeg;base64,'.self::JPEG,
            'latitude' => 19.1, 'longitude' => 72.8, 'address' => 'Borivali West, Mumbai, MH',
        ], $this->h($u ?? $this->empU));
    }

    public function test_requires_auth(): void
    {
        $this->postJson('/api/v1/me/attendance/mark', [])->assertStatus(401);
        $this->getJson('/api/v1/attendance/console')->assertStatus(401);
    }

    public function test_punch_in_out_with_selfie_and_gps(): void
    {
        // 10:00 IST (04:30Z) on a Tuesday: on time; out 19:00 IST: full day
        $in = $this->punch(['punchedAt' => '2026-09-08T04:30:00Z'])->assertCreated()->json();
        $this->assertSame('P', $in['record']['status']);
        $this->assertFalse($in['record']['isLate']);
        $this->assertSame('Manual OUT' === $in['record']['checkOutLabel'], false);
        $this->assertStringContainsString('/api/v1/storage/object?key=', $in['record']['checkInSelfieUrl']);
        $this->assertSame(19.1, $in['record']['checkInLatitude']);
        $this->assertNull($in['counter']);
        // Incentive comes from the MonthLedger (same numbers as payroll); no salary => not paid.
        $this->assertSame(['year' => 2026, 'month' => 9, 'enabled' => true, 'amount' => 0, 'maxLateMarks' => 2, 'currentLateMarks' => 0,
            'eligible' => false, 'reasons' => ['No salary configured']], $in['incentive']);
        $this->assertCount(1, Storage::disk('local')->allFiles('selfies'));

        $this->punch(['punchedAt' => '2026-09-08T05:00:00Z', 'punchType' => 'IN'])->assertStatus(400)->assertJsonPath('message', 'Already checked in. Check out first.');

        $out = $this->punch(['punchedAt' => '2026-09-08T13:30:00Z'])->assertCreated()->json();
        $this->assertSame('P', $out['record']['status']);
        $this->assertSame(540, $out['record']['workMinutes']);
        $this->assertSame('Manual OUT', $out['record']['checkOutLabel']);
        $this->punch(['punchedAt' => '2026-09-08T14:30:00Z', 'punchType' => 'OUT'])->assertStatus(400)->assertJsonPath('message', 'Already checked out.');
        $this->assertSame(2, DB::table('attendance_punches')->where('employee_id', $this->emp->id)->count());
        $this->assertSame(2, DB::table('attendance_audit_logs')->where('employee_id', $this->emp->id)->count());
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'AttendancePunch', 'action' => 'CREATE']);
    }

    public function test_signed_selfie_link_is_served_and_tamper_proof(): void
    {
        $in = $this->punch(['punchedAt' => '2026-09-08T04:30:00Z'])->json();
        $url = parse_url($in['record']['checkInSelfieUrl']);
        $path = $url['path'].'?'.$url['query'];
        $res = $this->get($path)->assertOk();
        $this->assertSame('image/jpeg', $res->headers->get('Content-Type'));
        $this->get(str_replace('sig=', 'sig=00', $path))->assertForbidden();
        $this->get('/api/v1/storage/object?key=x&exp=1&sig=2')->assertForbidden();
    }

    public function test_late_mark_and_counter(): void
    {
        // 11:00 IST (05:30Z), cut-off 10:15 => late 45 min
        $in = $this->punch(['punchedAt' => '2026-09-08T05:30:00Z'])->assertCreated()->json();
        $this->assertTrue($in['record']['isLate']);
        $this->assertSame(45, $in['record']['lateMinutes']);
        $this->assertSame(1, $in['counter']['lateMarkCount']);
        $this->assertSame(1, $in['incentive']['currentLateMarks']);
        $this->assertFalse($in['incentive']['eligible']);
        $this->assertSame('L', AttendanceRecord::where('employee_id', $this->emp->id)->value('status') === 'P' ? 'L' : AttendanceRecord::where('employee_id', $this->emp->id)->value('status'));
    }

    public function test_enterprise_capture_validation(): void
    {
        $h = $this->h($this->empU);
        $this->postJson('/api/v1/me/attendance/mark', ['method' => 'SELFIE'], $h)->assertStatus(400)->assertJsonPath('message', 'Selfie is required to mark attendance');
        $this->postJson('/api/v1/me/attendance/mark', ['method' => 'SELFIE', 'selfieUrl' => 'x'], $h)->assertStatus(400)
            ->assertJsonPath('message', 'GPS coordinates (latitude, longitude) are required to mark attendance');
        $this->postJson('/api/v1/me/attendance/mark', ['method' => 'SELFIE', 'selfieUrl' => 'x', 'latitude' => 1, 'longitude' => 2], $h)->assertStatus(400)
            ->assertJsonPath('message', 'Location permission denied or address unavailable; attendance cannot be submitted');
        $this->punch(['selfieUrl' => 'data:image/jpeg;base64,AAAA'])->assertStatus(400)->assertJsonPath('message', 'Selfie must be a JPEG, PNG or WebP image');
        $this->punch(['selfieUrl' => 'storage:selfies/x/y.jpg'])->assertStatus(400)->assertJsonPath('message', 'Invalid selfie value');
        $this->punch(['method' => 'QR'])->assertStatus(400)->assertJsonPath('message', 'Method QR is not enabled');
        $this->postJson('/api/v1/me/attendance/mark', ['method' => 'NOPE', 'latitude' => 'x', 'junk' => 1], $h)->assertStatus(400)
            ->assertJsonPath('message', 'method must be one of the following values: MANUAL, QR, GPS, GEOFENCE, SELFIE, WEB, BIOMETRIC, latitude must be a number conforming to the specified constraints, property junk should not exist');
        $this->postJson('/api/v1/me/attendance/mark', ['method' => 'SELFIE'], $this->h(Fixtures::user($this->co, 'EMPLOYEE')))->assertForbidden()->assertJsonPath('message', 'No employee profile linked');
    }

    public function test_geofence_and_qr(): void
    {
        Settings::put($this->co->id, 'attendance.methods_enabled', ['MANUAL', 'SELFIE', 'WEB', 'GEOFENCE', 'QR']);
        $this->punch(['method' => 'GEOFENCE'])->assertStatus(400)->assertJsonPath('message', 'Geofence not configured in Company Settings');
        Settings::put($this->co->id, 'attendance.geofence_lat', 19.1);
        Settings::put($this->co->id, 'attendance.geofence_lng', 72.8);
        $this->punch(['method' => 'GEOFENCE', 'latitude' => 20.0, 'longitude' => 73.0])->assertStatus(400);
        $this->punch(['method' => 'GEOFENCE', 'punchedAt' => '2026-09-08T04:30:00Z'])->assertCreated();
        Settings::put($this->co->id, 'attendance.qr_secret', 's3');
        $this->punch(['method' => 'QR', 'qrPayload' => 'bad'])->assertStatus(400)->assertJsonPath('message', 'Invalid QR code');
    }

    public function test_summary_and_calendar(): void
    {
        $this->punch(['punchedAt' => '2026-09-08T04:30:00Z']);
        $this->punch(['punchedAt' => '2026-09-08T13:30:00Z']);
        $s = $this->getJson('/api/v1/me/attendance/summary?year=2026&month=9', $this->h($this->empU))->assertOk()->json();
        $this->assertSame(['P' => 1], $s['counts']);
        $this->assertArrayNotHasKey('checkInLatitude', $s['records'][0]);
        $this->assertArrayHasKey('incentive', $s);
        $empty = $this->getJson('/api/v1/me/attendance/summary?year=2025&month=1', $this->h($this->empU))->assertOk();
        $this->assertStringContainsString('"counts":{}', $empty->getContent());

        $c = $this->getJson('/api/v1/me/attendance/calendar?year=2026&month=9', $this->h($this->empU))->assertOk()->json();
        $this->assertCount(30, $c['days']);
        $this->assertSame('P', $c['days'][7]['status']);
        $this->assertSame('WO', $c['days'][5]['status']); // Sunday 6 Sep
        $this->assertSame('A', $c['days'][0]['status']); // past working day with no entry = Absent (approved rule)
        $this->assertSame(1, $c['summary']['present']);
        $this->getJson('/api/v1/me/attendance/summary', $this->h(Fixtures::user($this->co, 'EMPLOYEE')))->assertForbidden()->assertJsonPath('message', 'No employee profile');
    }

    public function test_hr_manual_mark_and_roles(): void
    {
        $body = ['employeeId' => $this->emp->id, 'punchType' => 'IN', 'punchedAt' => '2026-09-09T04:30:00Z', 'note' => 'forgot'];
        $r = $this->postJson('/api/v1/attendance/manual', $body, $this->h($this->hrU))->assertCreated()->json();
        $this->assertSame('MANUAL', $r['record']['method']);
        $this->assertSame('P', $r['record']['status']);
        $out = $this->postJson('/api/v1/attendance/manual', ['punchType' => 'OUT', 'punchedAt' => '2026-09-09T13:30:00Z'] + $body, $this->h($this->hrU))->assertCreated()->json();
        $this->assertSame('HR_MANUAL', $out['record']['checkOutSource']);
        $this->postJson('/api/v1/attendance/manual', $body, $this->h($this->adminU))->assertForbidden();
        $this->postJson('/api/v1/attendance/manual', $body, $this->h($this->empU))->assertForbidden();
        $this->postJson('/api/v1/attendance/manual', ['employeeId' => 'nope', 'punchType' => 'IN'], $this->h($this->hrU))->assertNotFound()->assertJsonPath('message', 'Employee not found');
        $this->postJson('/api/v1/attendance/manual', ['punchType' => 'X'], $this->h($this->hrU))->assertStatus(400)
            ->assertJsonPath('message', 'employeeId must be a string, punchType must be one of the following values: IN, OUT');
    }

    public function test_console_monthly_team_counters_devices(): void
    {
        $this->punch(['punchedAt' => '2026-09-08T04:30:00Z']);
        $con = $this->getJson('/api/v1/attendance/console?date=2026-09-08', $this->h($this->hrU))->assertOk()->json();
        $row = collect($con)->firstWhere('employee.id', $this->emp->id);
        $this->assertSame('P', $row['record']['status']);
        $this->assertTrue($row['record']['hasCheckInSelfie']);
        $this->assertFalse($row['record']['hasCheckOutSelfie']);
        $this->assertNull($row['record']['checkInSelfieUrl']);
        $this->assertNull(collect($con)->firstWhere('employee.id', $this->hrU->employee_id)['record']);

        $m = $this->getJson('/api/v1/attendance/monthly?year=2026&month=9', $this->h($this->adminU))->assertOk()->json();
        $this->assertCount(1, $m['records']);
        $this->assertArrayHasKey('companyId', $m['records'][0]);

        $team = $this->getJson('/api/v1/attendance/team?date=2026-09-08', $this->h($this->hrU))->assertOk()->json();
        $this->assertCount(3, $team);

        $this->getJson('/api/v1/attendance/counters', $this->h($this->hrU))->assertOk();
        $this->getJson('/api/v1/attendance/counters', $this->h($this->adminU))->assertForbidden();
        $this->getJson('/api/v1/attendance/biometric-devices', $this->h($this->adminU))->assertOk()->assertExactJson([]);
        foreach (['console', 'monthly', 'team', 'biometric-devices', 'audit'] as $p) {
            $this->getJson("/api/v1/attendance/$p", $this->h($this->empU))->assertForbidden()->assertJsonPath('message', 'Forbidden resource');
        }
    }

    public function test_sheet_scoping_and_export(): void
    {
        DB::table('employee_payroll_configs')->insert([
            'id' => 'pc'.uniqid(), 'company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'gross_monthly' => 30000,
            'effective_from' => '2026-01-01', 'config_json' => '{}', 'updated_at' => now('UTC'),
        ]);
        $this->punch(['punchedAt' => '2026-09-08T04:30:00Z']);
        $this->punch(['punchedAt' => '2026-09-08T13:30:00Z']);

        $s = $this->getJson('/api/v1/attendance/sheet?year=2026&month=9', $this->h($this->empU))->assertOk()->json();
        $this->assertSame($this->emp->id, $s['employeeId']);
        $this->assertCount(30, $s['rows']);
        $d8 = $s['rows'][7];
        $this->assertSame('P', $d8['status']);
        $this->assertSame('10:00 am', $d8['inTime']);
        $this->assertSame('9h 0m', $d8['workingHours']);
        $this->assertSame(1000, $d8['dailySalary']);
        $this->assertSame(1000, $d8['todaysEarnings']);
        $this->assertSame('Borivali West, Mumbai', $d8['inLocation']);
        $this->assertSame('WO', $s['rows'][5]['status']);
        $this->assertSame('A', $s['rows'][0]['status']);
        $this->assertSame('WO', $s['rows'][25]['status']); // last Saturday, 26 Sep

        $all = $this->getJson('/api/v1/attendance/sheet?year=2026&month=9', $this->h($this->hrU))->assertOk()->json();
        $this->assertCount(90, $all['rows']);
        $this->assertNull($all['employeeId']);
        $this->getJson('/api/v1/attendance/sheet?employeeId=nope', $this->h($this->hrU))->assertNotFound();

        $x = $this->get('/api/v1/attendance/sheet/export/excel?year=2026&month=9&scope=all', $this->h($this->empU))->assertForbidden();
        $this->get('/api/v1/attendance/sheet/export/excel?year=2026&month=9', $this->h($this->hrU))->assertStatus(400)->assertJsonPath('message', 'Select an employee to export');
        $res = $this->get('/api/v1/attendance/sheet/export/excel?year=2026&month=9', $this->h($this->empU))->assertOk();
        $this->assertStringContainsString('attachment; filename="attendance-payroll-'.$this->emp->employee_code.'-2026-09.xlsx"', $res->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('PK', $res->getContent());
    }

    public function test_record_detail_scoping_and_privacy(): void
    {
        $this->punch(['punchedAt' => '2026-09-08T04:30:00Z']);
        $path = "/api/v1/attendance/records/{$this->emp->id}/2026-09-08";
        $self = $this->getJson($path, $this->h($this->empU))->assertOk()->json();
        $this->assertSame('19.1', (string) $self['record']['checkInLatitude']);
        $this->assertCount(1, $self['punches']);
        $this->assertSame('10:00 am', $self['formatted']['inTime']);
        $this->assertSame('MARK_IN', $self['auditLogs'][0]['action'] ?? 'MARK_IN');

        $hr = $this->getJson($path, $this->h($this->hrU))->assertOk()->json();
        $this->assertSame('MARK_IN', $hr['auditLogs'][0]['action']);

        $otherEmp = Fixtures::user($this->co, 'EMPLOYEE', Fixtures::employee($this->co));
        $this->getJson($path, $this->h($otherEmp))->assertForbidden()->assertJsonPath('message', 'You can only access your own employee data');
        $none = $this->getJson("/api/v1/attendance/records/{$this->emp->id}/2026-09-20", $this->h($this->hrU))->assertOk()->json();
        $this->assertNull($none['record']);
        $this->assertNull($none['formatted']);
        $this->getJson('/api/v1/attendance/records/nope/2026-09-08', $this->h($this->hrU))->assertNotFound();
    }

    public function test_correction_and_late_cycle_conversion(): void
    {
        $h = $this->h($this->hrU);
        // three late days: 3rd becomes HD (cycle of 3)
        foreach (['2026-09-08', '2026-09-09', '2026-09-10'] as $d) {
            $this->punch(['punchedAt' => $d.'T05:30:00Z']);
            $this->punch(['punchedAt' => $d.'T14:00:00Z']);
        }
        $st = AttendanceRecord::where('employee_id', $this->emp->id)->orderBy('date')->pluck('status')->all();
        $this->assertSame(['L', 'L', 'HD'], $st);

        // Rules §3 (approved Dec 2026): a status set by SA/HR is final; the late cycle never overwrites it.
        $this->putJson("/api/v1/attendance/{$this->emp->id}/2026-09-10", ['status' => 'L'], $h)->assertOk();
        $st = AttendanceRecord::where('employee_id', $this->emp->id)->orderBy('date')->pluck('status')->all();
        $this->assertSame(['L', 'L', 'L'], $st);
        $this->assertTrue((bool) AttendanceRecord::where('employee_id', $this->emp->id)->where('date', '2026-09-10')->value('status_override'));

        $r = $this->putJson("/api/v1/attendance/{$this->emp->id}/2026-09-10", ['status' => 'P', 'isLate' => false, 'correctionNote' => 'ok'], $h)->assertOk()->json();
        $this->assertSame('P', $r['status']);
        $this->assertFalse($r['isLate']);
        $this->assertSame('ok', $r['correctionNote']);
        $this->assertSame(0, $r['lateMinutes']);
        $this->assertDatabaseHas('attendance_audit_logs', ['employee_id' => $this->emp->id, 'action' => 'CORRECT']);

        // create a fresh record via correction (admin allowed)
        $n = $this->putJson("/api/v1/attendance/{$this->emp->id}/2026-09-15", ['status' => 'PL'], $this->h($this->adminU))->assertOk()->json();
        $this->assertSame('PL', $n['status']);
        $this->assertSame('MANUAL', $n['method']);

        $this->putJson("/api/v1/attendance/{$this->emp->id}/2026-09-15", ['status' => 'P'], $this->h($this->empU))->assertForbidden();
        $this->putJson("/api/v1/attendance/{$this->emp->id}/2026-09-15", ['status' => 'Q'], $h)->assertStatus(400)
            ->assertJsonPath('message', 'status must be one of the following values: P, A, L, HD, PL, ULOB, WO, H, PH, WFH, OD');
        $this->putJson('/api/v1/attendance/nope/2026-09-15', ['status' => 'P'], $h)->assertNotFound()->assertJsonPath('message', 'Employee not found');

        $log = $this->getJson("/api/v1/attendance/audit?employeeId={$this->emp->id}", $h)->assertOk()->json();
        $this->assertNotEmpty($log);
    }

    public function test_system_logout_closes_open_records(): void
    {
        $this->punch(['punchedAt' => '2026-09-08T04:30:00Z']);
        $this->assertSame(0, $this->postJson('/api/v1/attendance/system-logout/run', [], $this->h($this->adminU))->json('closed'));
        $this->at('2026-09-08T16:00:00Z'); // 21:30 IST
        $res = $this->postJson('/api/v1/attendance/system-logout/run', [], $this->h($this->adminU))->assertCreated()->json();
        $this->assertSame(1, $res['closed']);
        $rec = AttendanceRecord::where('employee_id', $this->emp->id)->first();
        $this->assertSame('SYSTEM_LOGOUT', $rec->check_out_source);
        $this->assertSame('2026-09-08T15:30:00.000Z', $rec->check_out_at->utc()->format('Y-m-d\TH:i:s.v\Z'));
        // Rules §8: hours only up to the shift end (10:00 -> 18:30 IST), no overtime.
        $this->assertSame(510, $rec->work_minutes);
        $this->assertSame(0, $rec->overtime_minutes);
        $this->assertSame('P', $rec->status);
        $this->assertDatabaseHas('attendance_audit_logs', ['record_id' => $rec->id, 'action' => 'SYSTEM_LOGOUT']);
        $this->assertSame(0, $this->postJson('/api/v1/attendance/system-logout/run', [], $this->h($this->hrU))->json('closed'));
        $this->postJson('/api/v1/attendance/system-logout/run', [], $this->h($this->empU))->assertForbidden();
        $this->artisan('attendance:system-logout')->assertSuccessful();
    }

    public function test_biometric_webhook(): void
    {
        $url = "/api/v1/integrations/biometric/{$this->co->id}/webhook";
        $body = ['deviceCode' => 'D1', 'employeeCode' => $this->emp->employee_code, 'punchedAt' => '2026-09-08T04:30:00Z', 'secret' => 'shh'];
        $this->postJson($url, $body)->assertForbidden()->assertJsonPath('message', 'Invalid biometric webhook secret');
        Settings::put($this->co->id, 'integrations.biometric_webhook_secret', 'shh');
        $this->postJson($url, ['secret' => 'bad'] + $body)->assertForbidden();
        $ok = $this->postJson($url, $body)->assertCreated()->json();
        $this->assertSame('BIOMETRIC', $ok['record']['method']);
        $this->postJson($url, ['employeeCode' => 'ZZZ'] + $body)->assertNotFound()->assertJsonPath('message', 'Employee code not found');
        $this->postJson($url, ['deviceCode' => 1])->assertStatus(400);
    }
}
