import 'package:eitf_hrms/core/api/api_client.dart';
import 'package:eitf_hrms/core/api/token_store.dart';
import 'package:eitf_hrms/features/auth/data/auth_controller.dart';
import 'package:eitf_hrms/features/leave/data/leave_models.dart';
import 'package:eitf_hrms/features/leave/data/leave_repository.dart';
import 'package:eitf_hrms/features/leave/data/leave_validation.dart';
import 'package:eitf_hrms/features/leave/presentation/apply_leave_form.dart';
import 'package:eitf_hrms/features/leave/presentation/leave_admin_views.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

import 'api_client_test.dart' show FakeAdapter;

ApiClient apiWith(FakeAdapter a) => ApiClient.create(
    tokens: MemoryTokenStore()..accessToken = 't',
    adapter: a,
    baseUrl: 'http://x/api/v1',
    isWeb: false);

Widget host(FakeAdapter a, Widget child) => ProviderScope(
      overrides: [apiClientProvider.overrideWithValue(apiWith(a))],
      child: MaterialApp(home: Scaffold(body: SingleChildScrollView(child: child))),
    );

const cl = LeaveType(id: 't-cl', code: 'CL', name: 'Casual Leave', maxDaysPerRequest: 3);
const sl = LeaveType(id: 't-sl', code: 'SL', name: 'Sick Leave', requiresAttachment: true);
const other = LeaveType(id: 't-ot', code: 'OTHER', name: 'Other');
const noHalf = LeaveType(id: 't-nh', code: 'EL', name: 'Earned', allowHalfDay: false);

final d1 = DateTime(2026, 12, 7);

Map<String, dynamic> typeJson(LeaveType t) =>
    {'id': t.id, 'code': t.code, 'name': t.name};

void main() {
  group('validateLeave', () {
    String? v(LeaveType? t, DateTime? f, DateTime? to,
            {bool half = false, String? session, String? note, String? att, num? avail}) =>
        validateLeave(
            type: t, from: f, to: to, halfDay: half, halfDaySession: session,
            otherNote: note, attachmentUrl: att, available: avail);

    test('requires type and dates', () {
      expect(v(null, d1, d1), 'Select a leave type');
      expect(v(cl, null, d1), 'Select from and to dates');
    });
    test('to before from', () {
      expect(v(cl, d1, d1.subtract(const Duration(days: 1))), contains('on or after'));
    });
    test('max days per request', () {
      expect(v(cl, d1, d1.add(const Duration(days: 3)), avail: 10), 'Max 3 days allowed');
      expect(v(cl, d1, d1.add(const Duration(days: 2)), avail: 10), isNull);
    });
    test('half day rules', () {
      expect(v(noHalf, d1, d1, half: true, session: 'FIRST'), contains('not allowed'));
      expect(v(cl, d1, d1.add(const Duration(days: 1)), half: true, session: 'FIRST'),
          contains('single date'));
      expect(v(cl, d1, d1, half: true), contains('first or second'));
      expect(v(cl, d1, d1, half: true, session: 'SECOND', avail: 0.5), isNull);
    });
    test('other note and attachment', () {
      expect(v(other, d1, d1), 'Please describe the leave type (Other)');
      expect(v(other, d1, d1, note: 'family event'), isNull);
      expect(v(sl, d1, d1, avail: 5), 'Attachment required for this leave type');
      expect(v(sl, d1, d1, avail: 5, att: 'http://x/a.pdf'), isNull);
    });
    test('insufficient balance, exempt for OTHER and CO', () {
      expect(v(cl, d1, d1.add(const Duration(days: 1)), avail: 1),
          'Insufficient balance (1 available, 2 requested)');
      expect(v(other, d1, d1.add(const Duration(days: 4)), note: 'x', avail: 0), isNull);
    });
  });

  group('LeaveRepository', () {
    test('apply sends the contract body', () async {
      final a = FakeAdapter((o) async => (201, {'id': 'a1', 'status': 'PENDING', 'fromDate': '2026-12-07', 'toDate': '2026-12-07', 'days': 0.5}));
      final r = await LeaveRepository(apiWith(a)).apply(const ApplyRequest(
          leaveTypeId: 't-cl', fromDate: '2026-12-07', toDate: '2026-12-07',
          isHalfDay: true, halfDaySession: 'SECOND', reason: 'doctor'));
      expect(r.days, 0.5);
      final q = a.requests.single;
      expect(q.path, '/me/leave/apply');
      expect(q.data, {
        'leaveTypeId': 't-cl', 'fromDate': '2026-12-07', 'toDate': '2026-12-07',
        'isHalfDay': true, 'halfDaySession': 'SECOND', 'reason': 'doctor',
      });
    });

    test('withdraw and review hit the right endpoints', () async {
      final a = FakeAdapter((o) async => (200, {}));
      final repo = LeaveRepository(apiWith(a));
      await repo.withdraw('a1');
      await repo.review('a2', approve: false, comment: 'busy');
      expect(a.requests[0].method, 'PUT');
      expect(a.requests[0].path, '/me/leave/applications/a1/withdraw');
      expect(a.requests[1].path, '/leave/approvals/a2/review');
      expect(a.requests[1].data, {'status': 'REJECTED', 'comment': 'busy'});
    });

    test('balances parse available and nested type', () async {
      final a = FakeAdapter((o) async => (200, [
            {'leaveTypeId': 't-cl', 'available': 4.5, 'used': 1, 'leaveType': typeJson(cl)}
          ]));
      final b = await LeaveRepository(apiWith(a)).myBalances(year: 2026);
      expect(b.single.available, 4.5);
      expect(b.single.type?.code, 'CL');
      expect(a.requests.single.queryParameters, {'year': 2026});
    });

    test('balance sheet and ledger', () async {
      final a = FakeAdapter((o) async => o.path == '/leave/balance-sheet'
          ? (200, {
              'year': 2026,
              'sheet': [
                {
                  'employee': {'id': 'e1', 'employeeCode': 'E1', 'firstName': 'A', 'lastName': 'B'},
                  'balances': [{'leaveTypeId': 't-cl', 'available': 2, 'leaveType': typeJson(cl)}]
                }
              ]
            })
          : (200, [
              {'entryType': 'ACCRUAL', 'days': 1, 'balanceAfter': 3, 'createdAt': '2026-11-01T00:00:00.000Z'}
            ]));
      final repo = LeaveRepository(apiWith(a));
      expect((await repo.balanceSheet()).single.name, 'A B');
      final l = await repo.ledger('e1');
      expect(l.single.createdAt, '2026-11-01');
      expect(a.requests.last.path, '/employees/e1/leave/ledger');
    });
  });

  group('apply form', () {
    Widget form(FakeAdapter a, {DateTime? from, DateTime? to}) => host(
        a,
        ApplyLeaveForm(
          types: const [cl, sl],
          balances: const [
            LeaveBalance(leaveTypeId: 't-cl', available: 2),
            LeaveBalance(leaveTypeId: 't-sl', available: 5),
          ],
          initialFrom: from,
          initialTo: to,
        ));

    Future<void> chooseType(WidgetTester t, String text) async {
      await t.tap(find.byKey(const ValueKey('leave-type')));
      await t.pumpAndSettle();
      await t.tap(find.text(text).last);
      await t.pumpAndSettle();
    }

    testWidgets('shows validation errors and sends nothing', (t) async {
      final a = FakeAdapter((o) async => (200, {}));
      await t.pumpWidget(form(a));
      await t.tap(find.text('Apply for leave'));
      await t.pump();
      expect(find.text('Select a leave type'), findsOneWidget);
      await chooseType(t, 'Casual Leave (CL)');
      await t.tap(find.text('Apply for leave'));
      await t.pump();
      expect(find.text('Select from and to dates'), findsOneWidget);
      expect(a.requests, isEmpty);
    });

    testWidgets('insufficient balance blocks submit', (t) async {
      final a = FakeAdapter((o) async => (200, {}));
      await t.pumpWidget(form(a, from: d1, to: d1.add(const Duration(days: 2))));
      await chooseType(t, 'Casual Leave (CL)');
      await t.tap(find.text('Apply for leave'));
      await t.pump();
      expect(find.textContaining('Insufficient balance (2 available, 3 requested)'),
          findsOneWidget);
      expect(a.requests, isEmpty);
    });

    testWidgets('valid request posts and shows server errors', (t) async {
      var fail = false;
      final a = FakeAdapter((o) async => fail
          ? (400, {'statusCode': 400, 'message': 'Max 3 days allowed'})
          : (201, {'id': 'a1', 'status': 'PENDING', 'fromDate': '2026-12-07', 'toDate': '2026-12-08', 'days': 2}));
      await t.pumpWidget(form(a, from: d1, to: d1.add(const Duration(days: 1))));
      await chooseType(t, 'Casual Leave (CL)');
      await t.tap(find.text('Apply for leave'));
      await t.pumpAndSettle();
      expect(a.requests.single.data['fromDate'], '2026-12-07');
      expect(a.requests.single.data['toDate'], '2026-12-08');
      expect(find.text('Leave request submitted.'), findsOneWidget);

      fail = true;
      await t.tap(find.text('Apply for leave'));
      await t.pumpAndSettle();
      expect(find.text('Max 3 days allowed'), findsOneWidget);
    });
  });

  testWidgets('approvals tab approves with a comment', (t) async {
    final a = FakeAdapter((o) async {
      if (o.method == 'POST') return (200, {});
      return (200, [
        {
          'id': 'a9', 'fromDate': '2026-12-07T00:00:00.000Z', 'toDate': '2026-12-07T00:00:00.000Z',
          'days': 1, 'status': 'PENDING', 'leaveType': typeJson(cl),
          'employee': {'id': 'e1', 'employeeCode': 'E1', 'firstName': 'Asha', 'lastName': 'K'},
        }
      ]);
    });
    await t.pumpWidget(ProviderScope(
      overrides: [apiClientProvider.overrideWithValue(apiWith(a))],
      child: const MaterialApp(home: Scaffold(body: ApprovalsTab())),
    ));
    await t.pumpAndSettle();
    expect(find.textContaining('Asha K'), findsOneWidget);
    await t.tap(find.byKey(const ValueKey('approve-a9')));
    await t.pumpAndSettle();
    await t.enterText(find.byKey(const ValueKey('review-comment')), 'ok');
    await t.tap(find.byKey(const ValueKey('review-confirm')));
    await t.pumpAndSettle();
    final post = a.requests.firstWhere((r) => r.method == 'POST');
    expect(post.path, '/leave/approvals/a9/review');
    expect(post.data, {'status': 'APPROVED', 'comment': 'ok'});
  });
}
