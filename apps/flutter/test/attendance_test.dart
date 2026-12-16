import 'package:eitf_hrms/core/api/api_client.dart';
import 'package:eitf_hrms/core/api/api_error.dart';
import 'package:eitf_hrms/core/api/token_store.dart';
import 'package:eitf_hrms/features/attendance/data/attendance_models.dart';
import 'package:eitf_hrms/features/attendance/data/attendance_repository.dart';
import 'package:eitf_hrms/features/attendance/data/device_capture.dart';
import 'package:eitf_hrms/features/attendance/presentation/admin_views.dart';
import 'package:eitf_hrms/features/attendance/presentation/attendance_calendar.dart';
import 'package:eitf_hrms/features/attendance/presentation/my_attendance_view.dart';
import 'package:eitf_hrms/features/auth/data/auth_controller.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_riverpod/misc.dart' show Override;
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

import 'api_client_test.dart' show FakeAdapter;
import 'people_test_utils.dart';

ApiClient apiWith(FakeAdapter a) => ApiClient.create(
    tokens: MemoryTokenStore()..accessToken = 't',
    adapter: a,
    baseUrl: 'http://x/api/v1',
    isWeb: false);

Widget host(FakeAdapter a, Widget child, {List<Override> extra = const []}) =>
    ProviderScope(
      overrides: [
        apiClientProvider.overrideWithValue(apiWith(a)),
        ...extra,
      ],
      child: MaterialApp(home: Scaffold(body: child)),
    );

class FakeCapture implements DeviceCapture {
  @override
  Future<String?> takeSelfie() async => 'data:image/jpeg;base64,AAAA';
  @override
  Future<GeoFix> locate() async => const GeoFix(12.5, 77.25, 8);
}

Map<String, dynamic> calJson(int y, int m, {Map<int, String> statuses = const {}, int? today}) {
  final n = DateTime(y, m + 1, 0).day;
  return {
    'year': y,
    'month': m,
    'days': [
      for (var d = 1; d <= n; d++)
        {
          'date':
              '$y-${m.toString().padLeft(2, '0')}-${d.toString().padLeft(2, '0')}T00:00:00.000Z',
          'dayOfWeek': DateTime(y, m, d).weekday % 7,
          'status': statuses[d] ?? 'NONE',
          'isToday': d == today,
          'checkInAt': null,
          'checkOutAt': null,
        }
    ],
    'summary': {'present': 3, 'late': 1, 'absent': 0, 'totalWorkingDays': 22},
  };
}

void main() {
  group('AttendanceRepository', () {
    test('myCalendar parses days, summary and incentive', () async {
      final a = FakeAdapter((o) async {
        if (o.path == '/me/attendance/calendar') {
          expect(o.queryParameters, {'year': 2026, 'month': 11});
          return (200, calJson(2026, 11, statuses: {2: 'P', 3: 'L', 4: 'PL'}));
        }
        return (
          200,
          {
            'incentive': {
              'enabled': true,
              'amount': 500,
              'maxLateMarks': 2,
              'currentLateMarks': 1,
              'eligible': true
            }
          }
        );
      });
      final c = await AttendanceRepository(apiWith(a)).myCalendar(2026, 11);
      expect(c.days.length, 30);
      expect(c.days[2].status, 'L');
      expect(c.days.first.date, '2026-11-01'); // ISO datetime normalised
      expect(c.summary['present'], 3);
      expect(c.incentive?.eligible, true);
      expect(c.incentive?.amount, 500);
    });

    test('punch posts SELFIE body with GPS and address', () async {
      final a = FakeAdapter((o) async => (201, {'record': {}}));
      await AttendanceRepository(apiWith(a)).punch(const PunchRequest(
          punchType: 'IN',
          selfieDataUrl: 'data:image/jpeg;base64,AA',
          latitude: 1.5,
          longitude: 2.5,
          accuracyM: 9,
          address: 'Somewhere'));
      final r = a.requests.single;
      expect(r.path, '/me/attendance/mark');
      expect(r.method, 'POST');
      expect(r.data['method'], 'SELFIE');
      expect(r.data['punchType'], 'IN');
      expect(r.data['latitude'], 1.5);
      expect(r.data['selfieUrl'], startsWith('data:image/jpeg'));
      expect(r.data['address'], 'Somewhere');
    });

    test('monthly grid maps records to employee|date cells', () async {
      final a = FakeAdapter((o) async => (
            200,
            {
              'year': 2026,
              'month': 11,
              'employees': [
                {'id': 'e1', 'employeeCode': 'E001', 'firstName': 'Asha', 'lastName': 'K'}
              ],
              'records': [
                {'employeeId': 'e1', 'date': '2026-11-05T00:00:00.000Z', 'status': 'HD'}
              ]
            }
          ));
      final g = await AttendanceRepository(apiWith(a)).monthly(2026, 11);
      expect(g.statusAt('e1', '2026-11-05'), 'HD');
      expect(g.statusAt('e1', '2026-11-06'), AttStatus.none);
      expect(g.employees.single.name, 'Asha K');
    });

    test('setStatus PUTs and bulk reports partial failure', () async {
      final a = FakeAdapter((o) async => o.path.contains('/bad/')
          ? (403, {'statusCode': 403, 'message': 'Only Admin'})
          : (200, {}));
      final repo = AttendanceRepository(apiWith(a));
      final res = await repo.bulkSetStatus(['e1', 'bad', 'e2'], '2026-11-05', 'P');
      expect(res.succeeded, 2);
      expect(res.failed.keys, ['bad']);
      expect(a.requests.first.method, 'PUT');
      expect(a.requests.first.path, '/attendance/e1/2026-11-05');
      expect(a.requests.first.data, {'status': 'P'});
    });

    test('errors surface as ApiError', () async {
      final a = FakeAdapter((o) async => (403, {'statusCode': 403, 'message': 'No employee profile'}));
      expect(() => AttendanceRepository(apiWith(a)).myCalendar(2026, 11),
          throwsA(isA<ApiError>()));
    });
  });

  group('calendar widget', () {
    testWidgets('renders status codes with their colours and a legend', (t) async {
      final days = [
        for (final d in (calJson(2026, 11, statuses: {2: 'P', 3: 'A', 4: 'L'})['days'] as List))
          CalendarDay.fromJson((d as Map).cast<String, dynamic>())
      ];
      await t.pumpWidget(MaterialApp(
          home: Scaffold(
              body: SingleChildScrollView(
                  child: Column(children: [
        AttendanceCalendar(days: days),
        const StatusLegend(),
      ])))));
      // Nov 2026 starts on Sunday: day 1 is the first cell.
      Container cellOf(String date) => t
          .widget<InkWell>(find.byKey(ValueKey('cal-$date')))
          .child! as Container;
      Color fill(String date) =>
          ((cellOf(date).decoration! as BoxDecoration).color)!;
      expect(fill('2026-11-02'), AttStatus.color('P').withValues(alpha: 0.18));
      expect(fill('2026-11-03'), AttStatus.color('A').withValues(alpha: 0.18));
      expect(fill('2026-11-04'), AttStatus.color('L').withValues(alpha: 0.18));
      expect(find.text('L'), findsWidgets);
      expect(find.text('L Late'), findsOneWidget); // legend
      expect(find.text('PL Paid leave'), findsOneWidget);
    });

    testWidgets('my attendance shows summary and incentive', (t) async {
      final now = DateTime.now();
      final a = FakeAdapter((o) async => o.path == '/me/attendance/calendar'
          ? (200, calJson(now.year, now.month, statuses: {1: 'P'}))
          : (
              200,
              {
                'incentive': {
                  'enabled': true,
                  'amount': 500,
                  'maxLateMarks': 2,
                  'currentLateMarks': 3,
                  'eligible': false
                }
              }
            ));
      await t.pumpWidget(host(a, const MyAttendanceView()));
      await t.pumpAndSettle();
      expect(find.text('Present'), findsWidgets);
      expect(find.textContaining('not eligible'), findsOneWidget);
    });

    testWidgets('punch in sends selfie + GPS from the device capture', (t) async {
      final now = DateTime.now();
      final a = FakeAdapter((o) async {
        if (o.path == '/me/attendance/calendar') {
          return (200, calJson(now.year, now.month, today: now.day));
        }
        if (o.path == '/me/attendance/mark') return (201, {'record': {}});
        return (200, {});
      });
      await t.pumpWidget(host(a, const MyAttendanceView(),
          extra: [deviceCaptureProvider.overrideWithValue(FakeCapture())]));
      await t.pumpAndSettle();
      await t.tap(find.textContaining('Punch in'));
      await t.pumpAndSettle();
      final mark = a.requests.firstWhere((r) => r.path == '/me/attendance/mark');
      expect(mark.data['punchType'], 'IN');
      expect(mark.data['latitude'], 12.5);
      expect(find.text('Checked in.'), findsOneWidget);
    });
  });

  group('monthly grid', () {
    testWidgets('tapping a cell opens the day sheet and saves via PUT',
        (t) async {
      t.view.physicalSize = const Size(900, 1600);
      t.view.devicePixelRatio = 1;
      addTearDown(t.view.reset);
      final now = DateTime.now();
      final mm = now.month.toString().padLeft(2, '0');
      final a = FakeAdapter((o) async {
        if (o.method == 'PUT') return (200, {});
        if (o.path.startsWith('/attendance/records/')) {
          return (200, {'employee': {'id': 'e1', 'name': 'Asha K'}, 'record': {'status': 'P'}, 'punches': [], 'auditLogs': []});
        }
        return (
          200,
          {
            'year': now.year,
            'month': now.month,
            'employees': [
              {'id': 'e1', 'employeeCode': 'E001', 'firstName': 'Asha', 'lastName': 'K'}
            ],
            'records': []
          }
        );
      });
      await t.pumpWidget(peopleHost(a, const MonthlyGridView()));
      await t.pumpAndSettle();
      expect(find.text('Asha K'), findsOneWidget);

      await t.tap(find.byKey(const ValueKey('cell-e1-3')));
      await t.pumpAndSettle();
      await t.ensureVisible(find.byKey(const ValueKey('edit-status')));
      await t.tap(find.byKey(const ValueKey('edit-status')));
      await t.pumpAndSettle();
      await t.tap(find.text('HD  Half day').last);
      await t.pumpAndSettle();
      await t.enterText(find.byKey(const ValueKey('edit-note')), 'Left early');
      await t.ensureVisible(find.byKey(const ValueKey('edit-save')));
      await t.tap(find.byKey(const ValueKey('edit-save')));
      await t.pumpAndSettle();

      final put = a.requests.firstWhere((r) => r.method == 'PUT');
      expect(put.path, '/attendance/e1/${now.year}-$mm-03');
      expect(put.data['status'], 'HD');
      expect(put.data['note'], 'Left early');
    });
  });
}
