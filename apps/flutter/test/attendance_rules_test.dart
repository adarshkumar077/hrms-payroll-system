import 'package:eitf_hrms/core/api/api_error.dart';
import 'package:eitf_hrms/features/attendance/data/attendance_models.dart';
import 'package:eitf_hrms/features/attendance/data/attendance_repository.dart';
import 'package:eitf_hrms/features/attendance/data/ledger_models.dart';
import 'package:eitf_hrms/features/attendance/presentation/attendance_day_sheet.dart';
import 'package:eitf_hrms/features/attendance/presentation/ledger_view.dart';
import 'package:eitf_hrms/features/attendance/presentation/today_dashboard.dart';
import 'package:eitf_hrms/features/holidays/presentation/holidays_page.dart';
import 'package:eitf_hrms/features/leave/data/leave_models.dart';
import 'package:eitf_hrms/features/leave/presentation/apply_leave_form.dart';
import 'package:eitf_hrms/features/reports/presentation/reports_page.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

import 'api_client_test.dart' show FakeAdapter;
import 'attendance_test.dart' show apiWith, calJson;
import 'people_test_utils.dart';

Map<String, dynamic> ledgerJson({bool salary = true, bool ulobWarn = false}) => {
      'employee': {'id': 'e1', 'code': 'E001', 'name': 'Asha K'},
      'year': 2026,
      'month': 12,
      'calendarDays': 31,
      'grossMonthly': salary ? 31000 : null,
      'dailySalary': salary ? 1000 : null,
      'paidDays': 2,
      'unpaidDays': 1,
      'counts': {'present': 1, 'late': 1, 'absent': 1, 'halfDays': 1, 'lateHalfDays': 1},
      'ulob': {'inWindow': 3, 'warning': ulobWarn, 'windowMonths': 6},
      'days': [
        {'date': '2026-12-01', 'dayName': 'Tuesday', 'status': 'P', 'statusLabel': 'Present', 'counted': true, 'paid': true, 'fraction': 1, 'earning': salary ? 1000 : null},
        {'date': '2026-12-02', 'dayName': 'Wednesday', 'status': 'HD', 'statusLabel': 'Half day', 'isLate': true, 'lateNo': 3, 'lateConverted': true, 'earning': salary ? 500 : null, 'missingCheckout': true, 'override': true},
        {'date': '2026-12-03', 'dayName': 'Thursday', 'status': 'A', 'statusLabel': 'Absent', 'earning': salary ? 0 : null},
      ],
      'earnings': salary ? {'base': 1500, 'incentive': 0, 'extra': []} : null,
      'incentive': {'eligible': false, 'amount': 500, 'reasons': ['Half day taken', 'Absent']},
      'deductions': salary
          ? {'pf': 3600, 'tds': 15, 'esd': 500, 'esi': 0, 'pt': 0, 'other': [{'code': 'LOAN', 'name': 'Loan EMI', 'amount': 100}], 'otherTotal': 100}
          : null,
      'totalEarnings': salary ? 1500 : null,
      'totalDeductions': salary ? 4215 : null,
      'netPayable': salary ? -2715 : null,
    };

Map<String, dynamic> detailJson({List<Map<String, dynamic>> audits = const []}) => {
      'employee': {'id': 'e1', 'name': 'Asha K'},
      'date': '2026-12-02',
      'record': {
        'status': 'HD',
        'checkInAt': '2026-12-02T04:45:00.000Z',
        'checkOutAt': null,
        'isLate': true,
        'statusOverride': true,
        'missingCheckout': true,
      },
      'punches': [
        {'punchType': 'IN', 'latitude': 12.5, 'longitude': 77.5},
        {'punchType': 'OUT', 'mapsUrl': 'https://maps.example/out'},
      ],
      'auditLogs': audits,
    };

void bigView(WidgetTester t) {
  t.view.physicalSize = const Size(900, 2400);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
}

void main() {
  group('ledger models', () {
    test('null money stays null, never 0', () {
      final l = EmployeeLedger.fromJson(ledgerJson(salary: false));
      expect(l.grossMonthly, isNull);
      expect(l.totalEarnings, isNull);
      expect(l.netPayable, isNull);
      expect(l.days.first.earning, isNull);
      expect(l.hasSalary, false);
    });

    test('lateLabel shows number and half-day conversion', () {
      final l = EmployeeLedger.fromJson(ledgerJson());
      expect(lateLabel(l.days[1]), 'Late #3 → Half day');
      expect(lateLabel(l.days[0]), isNull);
    });

    test('record detail builds maps links from punches', () {
      final d = RecordDetail.fromJson(detailJson());
      expect(d.checkInMapsUrl, 'https://www.google.com/maps?q=12.5,77.5');
      expect(d.checkOutMapsUrl, 'https://maps.example/out');
      expect(d.statusOverride, true);
      expect(d.missingCheckout, true);
    });

    test('ledger repo unwraps first employee for multi responses', () async {
      final a = FakeAdapter((o) async => (200, {'year': 2026, 'month': 12, 'employees': [ledgerJson()]}));
      final l = await AttendanceRepository(apiWith(a)).ledger(2026, 12);
      expect(l.employee.name, 'Asha K');
      expect(a.requests.single.queryParameters, {'year': 2026, 'month': 12});
    });
  });

  group('ledger view', () {
    testWidgets('employee sees days, dashes for null money, no edit controls',
        (t) async {
      bigView(t);
      final a = FakeAdapter((o) async => (200, ledgerJson(salary: false)));
      await t.pumpWidget(peopleHost(a, const LedgerView(), roles: ['EMPLOYEE']));
      await t.pumpAndSettle();
      expect(find.text('Late #3 → Half day'), findsOneWidget);
      expect(find.text('Missing checkout'), findsOneWidget);
      expect(find.text('Set by admin'), findsOneWidget);
      expect(find.text('—'), findsWidgets);
      expect(find.textContaining('₹'), findsNothing);
      // employees never choose another employee
      expect(find.byKey(const ValueKey('ledger-employee')), findsNothing);
      await t.tap(find.byKey(const ValueKey('ledger-day-2026-12-02')));
      await t.pumpAndSettle();
      expect(find.byKey(const ValueKey('edit-save')), findsNothing);
      expect(a.requests.where((r) => r.method == 'PUT'), isEmpty);
      expect(a.requests.every((r) => !r.queryParameters.containsKey('employeeId')), true);
    });

    testWidgets('amounts section lists each deduction and net', (t) async {
      bigView(t);
      await t.pumpWidget(MaterialApp(
          home: Scaffold(
              body: SingleChildScrollView(
                  child: LedgerAmounts(ledger: EmployeeLedger.fromJson(ledgerJson()))))));
      expect(find.text('PF'), findsOneWidget);
      expect(find.text('Loan EMI'), findsOneWidget);
      expect(find.text('Net payable'), findsOneWidget);
      expect(find.byKey(const ValueKey('incentive-reasons')), findsOneWidget);
      expect(find.textContaining('Half day taken'), findsOneWidget);
    });

    testWidgets('ULOB warning banner', (t) async {
      bigView(t);
      await t.pumpWidget(MaterialApp(
          home: Scaffold(
              body: SingleChildScrollView(
                  child: LedgerBody(ledger: EmployeeLedger.fromJson(ledgerJson(ulobWarn: true)))))));
      expect(find.textContaining('ULOB warning'), findsOneWidget);
    });
  });

  group('day sheet', () {
    testWidgets('admin: history, badges, maps links and 409 message', (t) async {
      bigView(t);
      final a = FakeAdapter((o) async {
        if (o.method == 'PUT') {
          return (409, {'statusCode': 409, 'message': 'Payroll for this month is locked.'});
        }
        return (
          200,
          detailJson(audits: [
            {'id': '1', 'action': 'UPDATE', 'note': 'Fixed time', 'createdAt': '2026-12-03T05:00:00.000Z', 'actorName': 'Priya HR'}
          ])
        );
      });
      await t.pumpWidget(peopleHost(
          a,
          const SingleChildScrollView(
              child: AttendanceDaySheet(
                  employeeId: 'e1', employeeName: 'Asha K', date: '2026-12-02')),
          roles: ['HR']));
      await t.pumpAndSettle();
      expect(find.textContaining('edited by Priya HR on'), findsOneWidget);
      expect(find.text('Fixed time'), findsOneWidget);
      expect(find.text('Missing checkout'), findsOneWidget);
      expect(find.text('Set by admin'), findsOneWidget);
      expect(find.byKey(const ValueKey('maps-in')), findsOneWidget);
      expect(find.byKey(const ValueKey('maps-out')), findsOneWidget);

      // note is required
      await t.tap(find.byKey(const ValueKey('edit-save')));
      await t.pumpAndSettle();
      expect(find.textContaining('note explaining'), findsOneWidget);
      expect(a.requests.where((r) => r.method == 'PUT'), isEmpty);

      await t.tap(find.byKey(const ValueKey('edit-late')));
      await t.enterText(find.byKey(const ValueKey('edit-note')), 'Not late');
      await t.tap(find.byKey(const ValueKey('edit-save')));
      await t.pumpAndSettle();
      final put = a.requests.firstWhere((r) => r.method == 'PUT');
      expect(put.data, {'isLate': false, 'note': 'Not late'});
      expect(find.text('Payroll for this month is locked.'), findsOneWidget);
    });

    testWidgets('employee gets no edit form and no map links', (t) async {
      bigView(t);
      final a = FakeAdapter((o) async => (200, detailJson()));
      await t.pumpWidget(peopleHost(
          a,
          const SingleChildScrollView(
              child: AttendanceDaySheet(
                  employeeId: 'e1', employeeName: 'Me', date: '2026-12-02')),
          roles: ['EMPLOYEE']));
      await t.pumpAndSettle();
      expect(find.byKey(const ValueKey('edit-save')), findsNothing);
      expect(find.byKey(const ValueKey('edit-status')), findsNothing);
      expect(find.byKey(const ValueKey('maps-in')), findsNothing);
    });
  });

  group('dashboards', () {
    testWidgets('admin today cards and list', (t) async {
      bigView(t);
      final data = TodayDashboard.fromJson({
        'date': '2026-12-16',
        'totalEmployees': 10,
        'present': 6,
        'absent': 1,
        'halfDay': 1,
        'late': 2,
        'onLeave': 1,
        'weeklyOff': 0,
        'holiday': 0,
        'missingCheckouts': 1,
        'todaysEarnings': null,
        'employees': [
          {'employeeId': 'e1', 'employeeCode': 'E001', 'name': 'Asha K', 'status': 'P', 'statusLabel': 'Present', 'inTime': '2026-12-16T04:30:00.000Z', 'missingCheckout': true, 'earning': null, 'checkInMapsUrl': 'https://maps.example/in'}
        ],
      });
      await t.pumpWidget(MaterialApp(
          home: Scaffold(
              body: SingleChildScrollView(child: TodayDashboardView(data: data)))));
      expect(find.text('Total employees'), findsOneWidget);
      expect(find.text('10'), findsOneWidget);
      expect(find.text("Today's earnings"), findsOneWidget);
      expect(find.text('—'), findsWidgets); // null earnings, never ₹0
      expect(find.text('Missing checkout'), findsOneWidget);
      expect(find.byKey(const ValueKey('today-in-e1')), findsOneWidget);
    });

    testWidgets('employee view shows month stats, PL and ULOB banner', (t) async {
      bigView(t);
      final l = EmployeeLedger.fromJson(ledgerJson(ulobWarn: true));
      await t.pumpWidget(MaterialApp(
          home: Scaffold(
              body: SingleChildScrollView(
                  child: MyTodayView(ledger: l, today: l.dayOf('2026-12-02'), plBalance: 6)))));
      expect(find.textContaining('ULOB warning'), findsOneWidget);
      expect(find.text('PL balance'), findsOneWidget);
      expect(find.text('6'), findsOneWidget);
      expect(find.text('Late #3 → Half day'), findsOneWidget);
    });
  });

  group('punch', () {
    test('punch body carries no client time', () {
      final j = const PunchRequest(
              punchType: 'IN',
              selfieDataUrl: 'data:x',
              latitude: 1,
              longitude: 2,
              address: 'a')
          .toJson();
      for (final k in ['checkInAt', 'checkOutAt', 'at', 'time', 'punchedAt', 'timestamp']) {
        expect(j.containsKey(k), false, reason: k);
      }
    });
  });

  group('holidays', () {
    final hol = [
      {'id': 'h1', 'name': 'Diwali', 'date': '2026-11-08', 'type': 'FESTIVAL', 'scope': 'ALL', 'isPaid': true}
    ];

    testWidgets('paid switch PUTs isPaid', (t) async {
      bigView(t);
      final a = FakeAdapter((o) async => o.method == 'PUT' ? (200, {}) : (200, hol));
      await t.pumpWidget(peopleHost(a, const HolidaysPage()));
      await t.pumpAndSettle();
      await t.tap(find.byKey(const ValueKey('paid-h1')));
      await t.pumpAndSettle();
      final put = a.requests.firstWhere((r) => r.method == 'PUT');
      expect(put.path, '/holidays/h1');
      expect(put.data, {'isPaid': false});
    });

    testWidgets('mark weekly off posts WO unpaid', (t) async {
      bigView(t);
      final a = FakeAdapter((o) async => o.method == 'POST' ? (201, {}) : (200, hol));
      await t.pumpWidget(peopleHost(a, const HolidaysPage()));
      await t.pumpAndSettle();
      await t.tap(find.byKey(const ValueKey('add-weekly-off')));
      await t.pumpAndSettle();
      await t.tap(find.text('Select date'));
      await t.pumpAndSettle();
      await t.tap(find.text('OK'));
      await t.pumpAndSettle();
      await t.tap(find.text('Save'));
      await t.pumpAndSettle();
      final post = a.requests.firstWhere((r) => r.method == 'POST');
      expect(post.data['dayStatus'], 'WO');
      expect(post.data['isPaid'], false);
    });
  });

  group('leave', () {
    testWidgets('PL shows the max 1 per month hint', (t) async {
      bigView(t);
      const pl = LeaveType(id: 'pl', code: 'PL', name: 'Paid Leave');
      final a = FakeAdapter((o) async => (200, []));
      await t.pumpWidget(peopleHost(
          a,
          const SingleChildScrollView(
              child: ApplyLeaveForm(types: [pl], balances: [])),
          roles: ['EMPLOYEE']));
      await t.tap(find.byKey(const ValueKey('leave-type')));
      await t.pumpAndSettle();
      await t.tap(find.text('Paid Leave (PL)').last);
      await t.pumpAndSettle();
      expect(find.byKey(const ValueKey('pl-max-hint')), findsOneWidget);
    });
  });

  group('reports', () {
    test('formatCell shows a dash for missing money', () {
      expect(formatCell('netPay', null), '—');
      expect(formatCell('name', null), '');
    });

    for (final fmt in ['excel', 'pdf']) {
      testWidgets('download $fmt calls the export endpoint', (t) async {
        bigView(t);
        final a = FakeAdapter((o) async {
          if (o.path == '/employees') return (200, {'items': []});
          if (o.path.contains('/export/')) return (200, {});
          return (200, {'rows': [{'name': 'Asha', 'netPay': null}]});
        });
        await t.pumpWidget(peopleHost(a, const ReportsPage()));
        await t.pumpAndSettle();
        expect(find.text('Asha'), findsOneWidget);
        expect(find.text('—'), findsOneWidget);
        await t.tap(find.byKey(Key('att-report-$fmt')));
        await t.pump(const Duration(milliseconds: 200));
        final paths = a.requests.map((r) => r.path).toList();
        expect(paths, contains('/reports/attendance/daily'));
        expect(paths, contains('/reports/attendance/daily/export/$fmt'));
        final q = a.requests.last.queryParameters;
        expect(q['year'], DateTime.now().year);
        expect(q['month'], DateTime.now().month);
      });
    }
  });

  test('ApiError message survives for 409', () {
    expect(ApiError(message: 'm', statusCode: 409).message, 'm');
    expect(calJson(2026, 12)['year'], 2026);
  });
}
