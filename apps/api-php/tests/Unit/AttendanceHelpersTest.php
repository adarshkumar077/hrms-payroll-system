<?php

namespace Tests\Unit;

use App\Exceptions\ApiException;
use App\Services\Attendance\AttendanceCalendar;
use App\Services\Attendance\AttendanceFormat;
use App\Services\Attendance\AttendancePrivacy;
use App\Services\Attendance\DailyPay;
use App\Services\Attendance\SelfieStorage;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** Ports of attendance-calendar / attendance-privacy / selfie-storage specs (+ format, daily pay). */
class AttendanceHelpersTest extends TestCase
{
    private array $lastSat = ['date' => '2026-10-31', 'name' => 'Last Saturday Weekly Off', 'isPaid' => true];

    private function day(string $key, int $dow, ?array $holiday, bool $in = false): array
    {
        return AttendanceCalendar::resolveCalendarDay(['dateKey' => $key, 'utcDay' => $dow, 'holiday' => $holiday, 'lastSaturday' => $this->lastSat, 'hasCheckIn' => $in]);
    }

    public function test_sunday_is_paid_wo(): void
    {
        $this->assertSame(['autoStatus' => 'WO', 'holidayName' => 'Weekly Off', 'paid' => true, 'holidayType' => 'WEEKLY_OFF'], $this->day('2026-10-04', 0, null));
    }

    public function test_working_sunday_override_never_absent(): void
    {
        $r = $this->day('2026-10-04', 0, ['id' => '1', 'name' => 'Special', 'date' => '2026-10-04', 'type' => 'COMPANY', 'isPaid' => true, 'systemTag' => 'WORKING_DAY', 'dayStatus' => 'WORK']);
        $this->assertSame('WO', $r['autoStatus']);
        $this->assertTrue($r['paid']);
    }

    public function test_festival_office_and_unpaid_holidays(): void
    {
        $f = $this->day('2026-10-02', 5, ['id' => '2', 'name' => 'G', 'date' => '2026-10-02', 'type' => 'FESTIVAL', 'isPaid' => true, 'dayStatus' => 'PH']);
        $this->assertSame('PH', $f['autoStatus']);
        $this->assertSame('FESTIVAL', $f['holidayType']);
        $u = $this->day('2026-10-20', 2, ['id' => '4', 'name' => 'U', 'date' => '2026-10-20', 'type' => 'FESTIVAL', 'isPaid' => false, 'dayStatus' => 'PH']);
        $this->assertSame('PH', $u['autoStatus']);
        $this->assertFalse($u['paid']);
    }

    public function test_plain_day_and_punch_wins(): void
    {
        $r = $this->day('2026-10-06', 2, null);
        $this->assertNull($r['autoStatus']);
        $this->assertNull($r['holidayType']);
        $s = $this->day('2026-10-04', 0, null, true);
        $this->assertNull($s['autoStatus']);
        $this->assertSame('Weekly Off', $s['holidayName']);
    }

    public function test_last_saturday(): void
    {
        $this->assertSame('2026-10-31', AttendanceCalendar::lastSaturdayOfMonth(2026, 10));
        $off = AttendanceCalendar::resolveLastSaturdayOff(2026, 10, []);
        $this->assertSame('2026-10-31', $off['date']);
        $this->assertTrue($off['isPaid']);
    }

    public function test_repeat_yearly_projection(): void
    {
        $out = AttendanceCalendar::holidaysForMonth([['id' => 'a', 'name' => 'NY', 'date' => '2020-10-02', 'repeatYearly' => true]], 2026, 10);
        $this->assertSame('2026-10-02', $out[0]['date']);
        $this->assertSame([], AttendanceCalendar::holidaysForMonth([['id' => 'a', 'name' => 'NY', 'date' => '2020-10-02']], 2026, 10));
    }

    private function sample(): array
    {
        return [
            'id' => 'r', 'status' => 'P', 'checkOutSource' => 'MANUAL_OUT', 'latitude' => 19.1, 'longitude' => 72.8,
            'selfieUrl' => 'x', 'checkInLatitude' => 1, 'checkInAddress' => 'a', 'checkOutMapsUrl' => 'm', 'sourceNote' => '{}',
            'punches' => [['punchType' => 'IN', 'latitude' => 1, 'selfieUrl' => 's', 'address' => 'a']],
            'auditLogs' => [['action' => 'MARK_IN', 'beforeJson' => '{}', 'afterJson' => '{}']],
        ];
    }

    public function test_privacy_strips_geo_for_employees(): void
    {
        $o = AttendancePrivacy::sanitizeAttendanceRecord($this->sample(), false);
        foreach (['latitude', 'longitude', 'selfieUrl', 'checkInLatitude', 'checkInAddress', 'checkOutMapsUrl', 'sourceNote'] as $k) {
            $this->assertArrayNotHasKey($k, $o);
        }
        $this->assertSame('P', $o['status']);
        $this->assertSame('Manual OUT', $o['checkOutLabel']);
        $this->assertArrayNotHasKey('latitude', $o['punches'][0]);
        $this->assertArrayHasKey('punchType', $o['punches'][0]);
        $this->assertNull($o['auditLogs'][0]['beforeJson']);
    }

    public function test_privacy_keeps_geo_for_privileged(): void
    {
        $o = AttendancePrivacy::sanitizeAttendanceRecord($this->sample(), true);
        $this->assertSame(19.1, $o['latitude']);
        $this->assertSame('Manual OUT', $o['checkOutLabel']);
        $s = $this->sample();
        $s['checkOutSource'] = 'SYSTEM_LOGOUT';
        $this->assertSame('Auto Checkout', AttendancePrivacy::sanitizeAttendanceRecord($s, false)['checkOutLabel']);
    }

    public function test_auto_checkout_schedule(): void
    {
        $this->assertSame('2026-09-08T15:30:00.000Z', AttendancePrivacy::autoCheckoutUtcForDateKey('2026-09-08')->format('Y-m-d\TH:i:s.v\Z'));
        $in = CarbonImmutable::parse('2026-09-08T03:30:00Z');
        $this->assertSame('2026-09-08T15:30:00Z', AttendancePrivacy::nextSystemLogoutAt($in)->format('Y-m-d\TH:i:s\Z'));
        $this->assertFalse(AttendancePrivacy::isDueForSystemLogout($in, CarbonImmutable::parse('2026-09-08T15:29:59Z')));
        $this->assertTrue(AttendancePrivacy::isDueForSystemLogout($in, CarbonImmutable::parse('2026-09-08T15:30:00Z')));
        $late = CarbonImmutable::parse('2026-09-08T16:00:00Z');
        $this->assertSame('2026-09-09T15:30:00Z', AttendancePrivacy::nextSystemLogoutAt($late)->format('Y-m-d\TH:i:s\Z'));
        $this->assertFalse(AttendancePrivacy::isDueForSystemLogout($late, CarbonImmutable::parse('2026-09-08T16:05:00Z')));
    }

    private const JPEG = "\xff\xd8\xff\xe0";

    private function du(string $b, string $mime = 'image/jpeg'): string
    {
        return "data:$mime;base64,".base64_encode($b);
    }

    public function test_selfie_decode(): void
    {
        $jpeg = self::JPEG.str_repeat("\x01", 64);
        $this->assertSame('image/jpeg', SelfieStorage::decodeDataUrl($this->du($jpeg))['mime']);
        $this->assertSame('image/png', SelfieStorage::decodeDataUrl($this->du("\x89PNG\r\n\x1a\n".str_repeat("\0", 16), 'image/png'))['mime']);
        $this->assertSame('image/webp', SelfieStorage::decodeDataUrl($this->du('RIFF'."\0\0\0\0".'WEBP'.str_repeat("\0", 8), 'image/webp'))['mime']);
        $this->assertSame($jpeg, SelfieStorage::decodeDataUrl($this->du($jpeg))['buffer']);
        $this->assertNull(SelfieStorage::detectImageMime('GIF89a....'));
    }

    public function test_selfie_rejections_and_limit(): void
    {
        foreach ([$this->du('<svg onload=alert(1)>'), 'https://x/y.jpg', 'data:image/jpeg;base64,'] as $bad) {
            try {
                SelfieStorage::decodeDataUrl($bad);
                $this->fail('expected 400');
            } catch (ApiException $e) {
                $this->assertSame(400, $e->getStatusCode());
            }
        }
        $big = self::JPEG.str_repeat("\0", SelfieStorage::MAX_BYTES);
        try {
            SelfieStorage::decodeDataUrl($this->du($big));
            $this->fail('too large');
        } catch (ApiException $e) {
            $this->assertStringContainsString('too large', $e->getMessage());
        }
        $ok = self::JPEG.str_repeat("\0", SelfieStorage::MAX_BYTES - 4);
        $this->assertSame(SelfieStorage::MAX_BYTES, strlen(SelfieStorage::decodeDataUrl($this->du($ok))['buffer']));
    }

    public function test_selfie_key_and_url_mapping(): void
    {
        $k = SelfieStorage::buildKey('c1', 'r1', 'OUT', CarbonImmutable::parse('2026-03-09T10:00:00Z'));
        $this->assertMatchesRegularExpression('#^selfies/c1/2026-03/r1-out-[0-9a-f]{16}\.jpg$#', $k);

        $rec = ['selfieUrl' => 'storage:selfies/c1/2026-03/r1-in-aa.jpg', 'checkOutSelfieUrl' => 'data:image/jpeg;base64,legacy',
            'punches' => [['selfieUrl' => 'storage:selfies/c1/2026-03/r1-out-bb.jpg']]];
        $signed = [];
        $out = SelfieStorage::mapUrls(AttendancePrivacy::sanitizeAttendanceRecord($rec, true), function ($k) use (&$signed) {
            $signed[] = $k;

            return 'https://signed/'.$k;
        });
        $this->assertSame('https://signed/selfies/c1/2026-03/r1-in-aa.jpg', $out['selfieUrl']);
        $this->assertSame('data:image/jpeg;base64,legacy', $out['checkOutSelfieUrl']);
        $this->assertSame('https://signed/selfies/c1/2026-03/r1-out-bb.jpg', $out['punches'][0]['selfieUrl']);

        $signed = [];
        $emp = SelfieStorage::mapUrls(AttendancePrivacy::sanitizeAttendanceRecord($rec, false), fn ($k) => 'x');
        $this->assertStringNotContainsString('storage:', json_encode($emp));
        $this->assertSame([], $signed);
        $this->assertNull(SelfieStorage::mapUrls(null, fn ($k) => $k));
    }

    public function test_format_helpers(): void
    {
        $this->assertSame('8h 32m', AttendanceFormat::formatMinutes(512));
        $this->assertSame('—', AttendanceFormat::formatMinutes(null));
        $this->assertSame('08:58', AttendanceFormat::formatHoursClock(538));
        $this->assertSame('10:31 am', AttendanceFormat::formatTime(CarbonImmutable::parse('2026-01-01T05:01:00Z')));
        $this->assertSame('Borivali West, Mumbai', AttendanceFormat::shortLocation('Borivali West, Mumbai, MH'));
        $this->assertSame('19.10000, 72.80000', AttendanceFormat::shortLocation(null, 19.1, 72.8));
        $this->assertSame('—', AttendanceFormat::shortLocation(' ', null, null));
        $this->assertSame('https://www.google.com/maps?q=19,72.5', AttendanceFormat::buildMapsUrl(19.0, 72.5));
        $this->assertSame(480, AttendanceFormat::workMinutesBetween(null, null, 480));
    }

    public function test_daily_pay(): void
    {
        $d = DailyPay::dailySalary('31000.00', 31);
        $this->assertSame(1000.0, $d);
        $this->assertSame(1000.0, DailyPay::dailyEarning('P', $d)['amount']);
        $this->assertSame(500.0, DailyPay::dailyEarning('HD', $d)['amount']);
        $this->assertSame(-1000.0, DailyPay::dailyEarning('A', $d)['amount']);
        $this->assertSame(0.0, DailyPay::dailyEarning('PH', $d, ['holidayPaid' => false])['amount']);
        $this->assertSame(2000.0, DailyPay::dailyEarning('WO', $d, ['workedOnWeekOff' => true])['amount']);
        $this->assertSame(0.0, DailyPay::dailySalary(31000, 0));
    }
}
