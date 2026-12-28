<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\AttendanceMediaPurge;
use App\Services\Attendance\AttendanceService;
use App\Support\Cuid;
use App\Support\Settings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Fixtures;
use Tests\TestCase;

/** Attendance capture / editing rules approved in December 2026 (docs/ATTENDANCE-PAYROLL-RULES.md §3, §8). */
class AttendanceRulesTest extends TestCase
{
    use DatabaseTransactions;

    private Company $co;

    private Employee $emp;

    private User $empU;

    private User $hrU;

    private const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBD';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->co = Fixtures::company();
        $this->emp = Fixtures::employee($this->co, ['first_name' => 'Asha']);
        $this->empU = Fixtures::user($this->co, 'EMPLOYEE', $this->emp);
        $this->hrU = Fixtures::user($this->co, 'HR', Fixtures::employee($this->co), ['display_name' => 'Hema HR']);
        // ₹31,000 gross → ₹1,000 a day in October (31 days)
        DB::table('employee_payroll_configs')->insert([
            'id' => Cuid::generate(), 'company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'gross_monthly' => 31000,
            'effective_from' => '2026-01-01', 'config_json' => '{}', 'updated_at' => now('UTC'),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $iso): void
    {
        Carbon::setTestNow(Carbon::parse($iso));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($iso));
    }

    private function punch(array $extra = [])
    {
        return $this->postJson('/api/v1/me/attendance/mark', $extra + [
            'method' => 'SELFIE', 'selfieUrl' => 'data:image/jpeg;base64,'.self::JPEG,
            'latitude' => 19.1, 'longitude' => 72.8, 'address' => 'Borivali West, Mumbai, MH',
        ], $this->authHeaders($this->empU));
    }

    private function edit(string $date, array $body, ?User $u = null)
    {
        return $this->putJson("/api/v1/attendance/{$this->emp->id}/{$date}", $body, $this->authHeaders($u ?? $this->hrU));
    }

    private function rec(string $date): ?AttendanceRecord
    {
        return AttendanceRecord::where('employee_id', $this->emp->id)->where('date', $date)->first();
    }

    // ── 1. editing ──────────────────────────────────────────────────────────────

    public function test_status_edit_is_final_and_earnings_follow_the_ledger(): void
    {
        $this->edit('2026-10-05', ['status' => 'A'])->assertOk();
        $this->assertSame(0.0, (float) (string) $this->rec('2026-10-05')->todays_earnings);

        $r = $this->edit('2026-10-05', ['status' => 'PL', 'note' => 'approved by phone'])->assertOk()->json();
        $this->assertSame('PL', $r['status']);
        $this->assertTrue($r['statusOverride']);
        $this->assertSame('approved by phone', $r['correctionNote']);
        $this->assertSame(1000, $r['todaysEarnings']); // A → PL: stored earning is never stale

        // A late day set to P by SA stays P through the late-mark cycle.
        foreach (['2026-10-06', '2026-10-07', '2026-10-08'] as $d) {
            $this->edit($d, ['checkInAt' => $d.'T11:00', 'checkOutAt' => '19:30'])->assertOk();
        }
        $this->assertSame(['L', 'L', 'HD'], [$this->rec('2026-10-06')->status, $this->rec('2026-10-07')->status, $this->rec('2026-10-08')->status]);
        $this->edit('2026-10-08', ['status' => 'P'])->assertOk();
        app(AttendanceService::class)->reapplyLateConversionsForMonth($this->co->id, $this->emp->id, 2026, 10);
        $this->assertSame('P', $this->rec('2026-10-08')->status);
        $this->assertSame(1000.0, (float) (string) $this->rec('2026-10-08')->todays_earnings);
    }

    public function test_time_edit_recomputes_late_hours_and_keeps_system_logout_label(): void
    {
        $r = $this->edit('2026-10-05', ['checkInAt' => '2026-10-05T11:00:00', 'checkOutAt' => '19:00'])->assertOk()->json();
        $this->assertTrue($r['isLate']);
        $this->assertSame(45, $r['lateMinutes']); // vs 10:15 IST
        $this->assertSame(480, $r['workMinutes']);
        $this->assertSame('L', $r['status']);
        $this->assertSame('HR_MANUAL', $r['checkOutSource']);
        $this->assertFalse($r['statusOverride']);

        // explicit isLate wins over the computed one
        $r = $this->edit('2026-10-05', ['isLate' => false])->assertOk()->json();
        $this->assertFalse($r['isLate']);
        $this->assertSame(0, $r['lateMinutes']);

        // check-in moved to on time → late cleared
        $r = $this->edit('2026-10-05', ['checkInAt' => '10:00', 'isLate' => true, 'lateMinutes' => 5])->assertOk()->json();
        $this->assertTrue($r['isLate']);
        $this->assertSame(5, $r['lateMinutes']);
        $r = $this->edit('2026-10-05', ['checkInAt' => '09:55'])->assertOk()->json();
        $this->assertFalse($r['isLate']);
        $this->assertSame(545, $r['workMinutes']);

        $this->edit('2026-10-05', ['checkInAt' => '20:00'])->assertStatus(400)->assertJsonPath('message', 'Check-out time must be after check-in time');

        // auto checkout day: re-sending the same checkout keeps SYSTEM_LOGOUT
        $this->at('2026-10-06T04:30:00Z');
        $this->punch()->assertCreated();
        $this->at('2026-10-06T16:00:00Z');
        app(AttendanceService::class)->applySystemLogouts();
        $sys = $this->rec('2026-10-06');
        $this->assertSame('SYSTEM_LOGOUT', $sys->check_out_source);
        $r = $this->edit('2026-10-06', ['status' => 'P', 'checkOutAt' => '2026-10-06T15:30:00.000Z'])->assertOk()->json();
        $this->assertSame('SYSTEM_LOGOUT', $r['checkOutSource']);
        $this->assertSame(510, $r['workMinutes']);
        $r = $this->edit('2026-10-06', ['checkOutAt' => '18:45'])->assertOk()->json();
        $this->assertSame('HR_MANUAL', $r['checkOutSource']);
        $this->assertSame(525, $r['workMinutes']);
        $this->assertSame('P', $r['status']); // SA-set status kept
    }

    public function test_audit_shows_editor_name_and_before_after(): void
    {
        $this->edit('2026-10-05', ['status' => 'A'])->assertOk();
        $this->edit('2026-10-05', ['status' => 'WFH', 'correctionNote' => 'client visit'])->assertOk();

        $d = $this->getJson("/api/v1/attendance/records/{$this->emp->id}/2026-10-05", $this->authHeaders($this->hrU))->assertOk()->json();
        $this->assertCount(2, $d['auditLogs']);
        $last = $d['auditLogs'][1];
        $this->assertSame('CORRECT', $last['action']);
        $this->assertSame('Hema HR', $last['actorName']);
        $this->assertSame('client visit', $last['note']);
        $this->assertNotEmpty($last['createdAt']);
        $this->assertSame('A', json_decode($last['beforeJson'], true)['status']);
        $this->assertSame('WFH', json_decode($last['afterJson'], true)['status']);

        $all = $this->getJson("/api/v1/attendance/audit?employeeId={$this->emp->id}", $this->authHeaders($this->hrU))->assertOk()->json();
        $this->assertSame(['Hema HR', 'Hema HR'], array_column($all, 'actorName'));

        // the employee sees the history of their own day, without the before/after snapshots
        $own = $this->getJson("/api/v1/attendance/records/{$this->emp->id}/2026-10-05", $this->authHeaders($this->empU))->assertOk()->json();
        $this->assertSame('Hema HR', $own['auditLogs'][1]['actorName']);
        $this->assertNull($own['auditLogs'][1]['beforeJson']);
    }

    public function test_payroll_lock_blocks_every_attendance_change(): void
    {
        $this->edit('2026-10-05', ['status' => 'P'])->assertOk();
        DB::table('payroll_runs')->insert(['id' => Cuid::generate(), 'company_id' => $this->co->id, 'year' => 2026, 'month' => 10,
            'status' => 'APPROVED', 'updated_at' => now('UTC')]);
        $msg = 'Payroll for October 2026 is approved/locked; attendance can no longer be changed';

        $this->edit('2026-10-05', ['status' => 'A'])->assertStatus(409)->assertJsonPath('message', $msg);
        $this->postJson('/api/v1/attendance/manual', ['employeeId' => $this->emp->id, 'punchType' => 'IN', 'punchedAt' => '2026-10-07T04:30:00Z'],
            $this->authHeaders($this->hrU))->assertStatus(409)->assertJsonPath('message', $msg);
        $this->at('2026-10-07T04:30:00Z');
        $this->punch()->assertStatus(409)->assertJsonPath('message', $msg);
        $this->assertSame('P', $this->rec('2026-10-05')->status);

        DB::table('payroll_runs')->where('company_id', $this->co->id)->update(['status' => 'LOCKED']);
        $this->edit('2026-10-05', ['status' => 'A'])->assertStatus(409);
        DB::table('payroll_runs')->where('company_id', $this->co->id)->update(['status' => 'DRAFT']);
        $this->edit('2026-10-05', ['status' => 'A'])->assertOk();
        $this->edit('2026-11-02', ['status' => 'A'])->assertOk();
    }

    // ── 2. employee punches ─────────────────────────────────────────────────────

    public function test_employee_punch_uses_server_time_and_cannot_reopen_a_closed_day(): void
    {
        $this->at('2026-10-06T04:30:00Z');
        $in = $this->punch(['punchedAt' => '2026-10-01T03:00:00Z'])->assertCreated()->json();
        $this->assertSame('2026-10-06T04:30:00.000Z', $in['record']['checkInAt']);
        $this->assertSame('2026-10-06T00:00:00.000Z', $in['record']['date']);

        $this->at('2026-10-06T13:30:00Z');
        $this->punch(['punchedAt' => '2026-10-06T20:00:00Z'])->assertCreated()->assertJsonPath('record.checkOutAt', '2026-10-06T13:30:00.000Z');
        $this->at('2026-10-06T14:00:00Z');
        $this->punch()->assertStatus(400)->assertJsonPath('message', 'Attendance for today is already closed');
        $this->punch(['punchType' => 'IN'])->assertStatus(400)->assertJsonPath('message', 'Attendance for today is already closed');

        // a day SA/HR set cannot be punched into
        $this->edit('2026-10-07', ['status' => 'A'])->assertOk();
        $this->at('2026-10-07T04:30:00Z');
        $this->punch()->assertStatus(400)->assertJsonPath('message', 'Attendance for today was set by HR');

        // HR manual mark and the biometric webhook keep their punch time
        $m = $this->postJson('/api/v1/attendance/manual', ['employeeId' => $this->emp->id, 'punchType' => 'IN', 'punchedAt' => '2026-10-08T04:00:00Z'],
            $this->authHeaders($this->hrU))->assertCreated()->json();
        $this->assertSame('2026-10-08T04:00:00.000Z', $m['record']['checkInAt']);
    }

    public function test_late_marks_only_feed_the_monthly_half_day_cycle(): void
    {
        foreach (['2026-10-05', '2026-10-06', '2026-10-07', '2026-10-08'] as $d) {
            $this->at($d.'T05:30:00Z'); // 11:00 IST
            $this->punch()->assertCreated();
            $this->at($d.'T14:00:00Z');
            $last = $this->punch()->assertCreated()->json();
        }
        $statuses = AttendanceRecord::where('employee_id', $this->emp->id)->orderBy('date')->pluck('status')->all();
        $this->assertSame(['L', 'L', 'HD', 'L'], $statuses); // no "4th late → ULOB"
        $this->assertSame(4, $last['counter']['lateMarkCount']);
        $this->assertSame(0, $last['counter']['ulobCount']);
        $this->assertSame(4, $last['incentive']['currentLateMarks']);
        $this->assertFalse($last['incentive']['eligible']);

        // the counter is per calendar month
        $this->at('2026-11-02T05:30:00Z');
        $this->assertSame(1, $this->punch()->assertCreated()->json('counter.lateMarkCount'));
    }

    public function test_incentive_and_ulob_shown_to_the_employee_match_the_ledger(): void
    {
        Settings::put($this->co->id, 'incentive.amount', 500);
        Fixtures::presentAllMonth($this->co, $this->emp, 2026, 9);
        $s = $this->getJson('/api/v1/me/attendance/summary?year=2026&month=9', $this->authHeaders($this->empU))->assertOk()->json();
        $this->assertTrue($s['incentive']['eligible']);
        $this->assertSame([], $s['incentive']['reasons']);
        $this->assertSame(['inWindow' => 0, 'warning' => false, 'windowMonths' => 6], $s['ulob']);

        foreach (['2026-09-08', '2026-09-09', '2026-09-10'] as $d) {
            $this->edit($d, ['status' => 'ULOB'])->assertOk();
        }
        $s = $this->getJson('/api/v1/me/attendance/summary?year=2026&month=9', $this->authHeaders($this->empU))->assertOk()->json();
        $this->assertFalse($s['incentive']['eligible']);
        $this->assertContains('ULOB in month', $s['incentive']['reasons']);
        $this->assertSame(3, $s['ulob']['inWindow']);
        $this->assertTrue($s['ulob']['warning']);
    }

    // ── 3. auto checkout ────────────────────────────────────────────────────────

    public function test_auto_checkout_counts_hours_only_to_shift_end(): void
    {
        $svc = app(AttendanceService::class);
        $this->at('2026-10-05T05:30:00Z'); // 11:00 IST, late
        $this->punch()->assertCreated();
        $this->at('2026-10-06T13:30:00Z'); // 19:00 IST: after the shift end
        $this->punch()->assertCreated();
        $this->at('2026-10-07T04:30:00Z'); // 10:00 IST; SA then sets WFH on the open day
        $this->punch()->assertCreated();
        $this->edit('2026-10-07', ['status' => 'WFH'])->assertOk();

        $this->at('2026-10-07T15:00:00Z'); // 20:30 IST: not yet due
        $this->assertSame(2, $svc->applySystemLogouts()['closed']);
        $this->at('2026-10-07T15:31:00Z');
        $this->assertSame(1, $svc->applySystemLogouts()['closed']);
        $this->assertSame(0, $svc->applySystemLogouts()['closed']); // idempotent

        $d5 = $this->rec('2026-10-05');
        $this->assertSame('SYSTEM_LOGOUT', $d5->check_out_source);
        $this->assertSame('2026-10-05T15:30:00.000Z', $d5->check_out_at->utc()->format('Y-m-d\TH:i:s.v\Z'));
        $this->assertSame(450, $d5->work_minutes); // 11:00 → 18:30
        $this->assertSame(0, $d5->overtime_minutes);
        $this->assertSame('HD', $d5->status);
        $this->assertSame(500.0, (float) (string) $d5->todays_earnings);
        $this->assertStringContainsString('Auto Checkout 9:00 PM', $d5->check_out_address);

        $d6 = $this->rec('2026-10-06');
        $this->assertSame(0, $d6->work_minutes);
        $this->assertSame('A', $d6->status);

        $d7 = $this->rec('2026-10-07');
        $this->assertSame('WFH', $d7->status); // SA-set status kept
        $this->assertSame(510, $d7->work_minutes);
    }

    public function test_scheduler_runs_auto_checkout_purge_and_accrual(): void
    {
        Artisan::call('schedule:list'); // loads routes/console.php
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->map(fn ($e) => [preg_replace('/^.*artisan.? /', '', (string) $e->command), $e->expression, (string) $e->timezone])->all();
        foreach ([
            ['attendance:system-logout', '0 21 * * *'],
            ['attendance:system-logout', '8 * * * *'],
            ['attendance:purge-media', '15 2 * * *'],
            ['leave:accrue', '30 0 1 * *'],
        ] as [$cmd, $expr]) {
            $this->assertContains([$cmd, $expr, 'Asia/Kolkata'], $events, "{$cmd} @ {$expr}");
        }
    }

    // ── 5. location data ────────────────────────────────────────────────────────

    public function test_console_has_both_locations_for_hr_only(): void
    {
        $this->at('2026-10-06T04:30:00Z');
        $this->punch()->assertCreated();
        $this->at('2026-10-06T13:30:00Z');
        $this->punch(['latitude' => 19.2, 'longitude' => 72.9, 'address' => 'Andheri, Mumbai'])->assertCreated();

        $con = $this->getJson('/api/v1/attendance/console?date=2026-10-06', $this->authHeaders($this->hrU))->assertOk()->json();
        $rec = collect($con)->firstWhere('employee.id', $this->emp->id)['record'];
        $this->assertStringContainsString('19.1', $rec['checkInMapsUrl']);
        $this->assertStringContainsString('19.2', $rec['checkOutMapsUrl']);
        $this->assertSame(19.1, $rec['checkInLatitude']);
        $this->assertSame(72.9, $rec['checkOutLongitude']);

        $this->getJson('/api/v1/attendance/console?date=2026-10-06', $this->authHeaders($this->empU))->assertForbidden();
        $other = Fixtures::user($this->co, 'EMPLOYEE', Fixtures::employee($this->co));
        $this->getJson("/api/v1/attendance/records/{$this->emp->id}/2026-10-06", $this->authHeaders($other))->assertForbidden();
        $sheet = $this->getJson("/api/v1/attendance/sheet?year=2026&month=10&employeeId={$this->emp->id}", $this->authHeaders($other))->assertOk()->json();
        $this->assertNotSame($this->emp->id, $sheet['employeeId']); // scoped to themselves
    }

    // ── 6. retention ────────────────────────────────────────────────────────────

    public function test_purge_media_clears_old_selfies_and_gps_but_keeps_times(): void
    {
        Storage::disk('local')->put('selfies/c1/2026-05/old-in-a.jpg', 'x');
        Storage::disk('local')->put('selfies/c1/2026-11/new-in-b.jpg', 'y');
        $old = AttendanceRecord::create([
            'company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'date' => '2026-05-11', 'status' => 'P',
            'check_in_at' => '2026-05-11 04:30:00', 'check_out_at' => '2026-05-11 13:30:00', 'work_minutes' => 540,
            'check_in_selfie_url' => 'storage:selfies/c1/2026-05/old-in-a.jpg', 'check_in_latitude' => 19.1, 'check_in_longitude' => 72.8,
            'check_in_address' => 'Borivali', 'check_in_maps_url' => 'https://maps.google.com/?q=19.1,72.8',
            'check_out_latitude' => 19.1, 'check_out_address' => 'Borivali', 'latitude' => 19.1, 'longitude' => 72.8,
            'source_note' => json_encode(['address' => 'Borivali', 'deviceInfo' => 'Pixel', 'accuracyM' => 5, 'note' => null]),
        ]);
        $new = AttendanceRecord::create([
            'company_id' => $this->co->id, 'employee_id' => $this->emp->id, 'date' => '2026-11-10', 'status' => 'P',
            'check_in_selfie_url' => 'storage:selfies/c1/2026-11/new-in-b.jpg', 'check_in_latitude' => 19.1,
        ]);
        DB::table('attendance_punches')->insert(['id' => Cuid::generate(), 'company_id' => $this->co->id, 'employee_id' => $this->emp->id,
            'record_id' => $old->id, 'punched_at' => '2026-05-11 04:30:00', 'punch_type' => 'IN', 'method' => 'SELFIE',
            'latitude' => 19.1, 'longitude' => 72.8, 'address' => 'Borivali', 'maps_url' => 'm', 'selfie_url' => 'storage:selfies/c1/2026-05/old-in-a.jpg']);
        DB::table('attendance_audit_logs')->insert(['id' => Cuid::generate(), 'company_id' => $this->co->id, 'record_id' => $old->id,
            'employee_id' => $this->emp->id, 'action' => 'MARK_IN', 'after_json' => json_encode(['status' => 'P', 'checkInLatitude' => 19.1, 'checkInAddress' => 'Borivali']),
            'created_at' => '2026-05-11 04:30:00']);

        $r = app(AttendanceMediaPurge::class)->run(CarbonImmutable::parse('2026-12-16T00:00:00Z'));
        $this->assertSame(1, $r['records']);
        $this->assertSame(1, $r['punches']);
        $this->assertSame(1, $r['files']); // the same object referenced twice is deleted once
        $this->assertSame(1, $r['auditLogs']);

        $o = $old->fresh();
        foreach (['check_in_selfie_url', 'check_in_latitude', 'check_in_longitude', 'check_in_address', 'check_in_maps_url', 'check_out_latitude', 'check_out_address', 'latitude', 'longitude'] as $c) {
            $this->assertNull($o->{$c}, $c);
        }
        $this->assertSame('P', $o->status);
        $this->assertSame(540, $o->work_minutes);
        $this->assertNotNull($o->check_in_at);
        $this->assertNotNull($o->check_out_at);
        $this->assertSame(['address' => null, 'deviceInfo' => 'Pixel', 'accuracyM' => null, 'note' => null], json_decode($o->source_note, true));
        $this->assertFalse(Storage::disk('local')->exists('selfies/c1/2026-05/old-in-a.jpg'));
        $p = DB::table('attendance_punches')->where('record_id', $old->id)->first();
        $this->assertNull($p->latitude);
        $this->assertNull($p->selfie_url);
        $this->assertSame('IN', $p->punch_type);
        $log = json_decode(DB::table('attendance_audit_logs')->where('record_id', $old->id)->value('after_json'), true);
        $this->assertSame(['status' => 'P', 'checkInLatitude' => null, 'checkInAddress' => null], $log);

        // recent data untouched; a second run changes nothing
        $this->assertSame(19.1, $new->fresh()->check_in_latitude);
        $this->assertTrue(Storage::disk('local')->exists('selfies/c1/2026-11/new-in-b.jpg'));
        $again = app(AttendanceMediaPurge::class)->run(CarbonImmutable::parse('2026-12-16T00:00:00Z'));
        $this->assertSame([0, 0, 0, 0], [$again['records'], $again['punches'], $again['files'], $again['auditLogs']]);

        $this->artisan('attendance:purge-media')->assertSuccessful();
    }

    // ── 8. employees never edit attendance ──────────────────────────────────────

    public function test_employees_cannot_change_attendance_except_their_own_punch(): void
    {
        $selfService = ['api/v1/me/attendance/mark', 'api/v1/me/attendance/punch', 'api/v1/integrations/biometric/{companyId}/webhook'];
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            $writes = array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']);
            if (! $writes || ! str_contains($uri, 'attendance') || in_array($uri, $selfService, true)) {
                continue;
            }
            $roles = collect($route->gatherMiddleware())->filter(fn ($m) => is_string($m) && str_starts_with($m, 'roles:'))
                ->flatMap(fn ($m) => explode(',', substr($m, 6)))->all();
            $this->assertNotEmpty($roles, "{$uri} must be role-restricted");
            $this->assertNotContains('EMPLOYEE', $roles, "{$uri} must not be open to EMPLOYEE");
            $checked++;
        }
        $this->assertGreaterThanOrEqual(3, $checked);

        $h = $this->authHeaders($this->empU);
        $this->putJson("/api/v1/attendance/{$this->emp->id}/2026-10-05", ['status' => 'P'], $h)->assertForbidden();
        $this->postJson('/api/v1/attendance/manual', ['employeeId' => $this->emp->id, 'punchType' => 'IN'], $h)->assertForbidden();
        $this->postJson('/api/v1/attendance/system-logout/run', [], $h)->assertForbidden();
        $this->assertNull($this->rec('2026-10-05'));
    }
}
