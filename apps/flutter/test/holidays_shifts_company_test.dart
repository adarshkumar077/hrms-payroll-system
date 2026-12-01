import 'package:eitf_hrms/core/api/api_client.dart';
import 'package:eitf_hrms/core/api/token_store.dart';
import 'package:eitf_hrms/features/company/data/company_repository.dart';
import 'package:eitf_hrms/features/company/presentation/company_settings_page.dart';
import 'package:eitf_hrms/features/holidays/data/holidays_repository.dart';
import 'package:eitf_hrms/features/holidays/presentation/holidays_page.dart';
import 'package:eitf_hrms/features/shifts/data/shifts_repository.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart' show Size;

import 'api_client_test.dart' show FakeAdapter;
import 'people_test_utils.dart';

ApiClient client(FakeAdapter a) => ApiClient.create(
    tokens: MemoryTokenStore()..accessToken = 'A',
    adapter: a,
    baseUrl: 'http://x/api/v1',
    isWeb: false);

final hol = [
  {
    'id': 'h2',
    'name': 'Diwali',
    'date': '2026-11-08T00:00:00.000Z',
    'type': 'FESTIVAL',
    'scope': 'ALL',
    'isPaid': true,
  },
  {
    'id': 'h1',
    'name': 'New Year',
    'date': '2026-01-01',
    'type': 'NATIONAL',
    'scope': 'ALL',
    'isPaid': false,
  },
];

void main() {
  test('holidays repo parses, sorts, uses /me for non-managers', () async {
    final a = FakeAdapter((o) async => o.path == '/me/holidays'
        ? (200, {'holidays': hol})
        : (200, hol));
    final r = HolidaysRepository(client(a));
    final list = await r.list(2026, manage: true);
    expect(list.first.name, 'New Year');
    expect(list.last.date, '2026-11-08');
    await r.list(2026, manage: false);
    expect(a.requests.last.path, '/me/holidays');
    await r.create({'name': 'x'});
    expect(a.requests.last.method, 'POST');
    await r.delete('h1');
    expect(a.requests.last.method, 'DELETE');
  });

  testWidgets('holiday list groups by month, add dialog validates',
      (tester) async {
    final a = FakeAdapter((o) async => (200, hol));
    tester.view.physicalSize = const Size(1000, 1200);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(peopleHost(a, const HolidaysPage()));
    await tester.pumpAndSettle();
    expect(find.text('Diwali'), findsOneWidget);
    expect(find.text('January'), findsOneWidget);
    expect(find.text('November'), findsOneWidget);
    await tester.tap(find.text('Add holiday'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Save'));
    await tester.pumpAndSettle();
    expect(find.text('Holiday name is required.'), findsOneWidget);
    expect(find.text('Date is required.'), findsOneWidget);
    expect(a.requests.where((r) => r.method == 'POST'), isEmpty);
  });

  test('shifts repo seeds defaults when empty; validates times', () async {
    var seeded = false;
    final a = FakeAdapter((o) async {
      if (o.path == '/shifts/seed-defaults') {
        seeded = true;
        return (201, [
          {
            'id': 's1',
            'code': 'GEN',
            'name': 'General',
            'startTime': '09:00',
            'endTime': '18:00'
          }
        ]);
      }
      return (200, []);
    });
    final list = await ShiftsRepository(client(a)).list();
    expect(seeded, true);
    expect(list.single.code, 'GEN');
    expect(isValidTime('09:30'), true);
    expect(isValidTime('24:00'), false);
    expect(isValidTime('9:30'), false);
  });

  test('shift assign and bulk bodies', () async {
    final a = FakeAdapter((o) async => (201, {}));
    final r = ShiftsRepository(client(a));
    await r.assign('e1', 's1', '2026-12-01');
    expect(a.requests.last.data,
        {'employeeId': 'e1', 'shiftId': 's1', 'date': '2026-12-01'});
    await r.assignBulk(['e1', 'e2'], 's1', '2026-12-01');
    expect(a.requests.last.path, '/shifts/assign/bulk');
    await r.review('c1', 'APPROVED');
    expect(a.requests.last.data, {'status': 'APPROVED'});
  });

  test('company update sends only contract keys', () async {
    final a = FakeAdapter((o) async => (200, {}));
    await CompanyRepository(client(a)).update({
      'name': 'EITF',
      'id': 'c1',
      'createdAt': 'x',
      'city': 'Pune',
    });
    final body = a.requests.single.data as Map;
    expect(body.keys.toSet(), {'name', 'city'});
  });

  testWidgets('company settings loads profile and policies', (tester) async {
    final a = FakeAdapter((o) async {
      switch (o.path) {
        case '/company':
          return (200, {'id': 'c1', 'name': 'EITF Pvt'});
        case '/company/settings':
          return (200, [
            {
              'key': 'leave.probation_months',
              'value': 7,
              'label': 'Probation months',
              'group': 'leave'
            }
          ]);
        default:
          return (200, [
            {'code': 'POSH', 'title': 'POSH Policy', 'isEnabled': true}
          ]);
      }
    });
    tester.view.physicalSize = const Size(1000, 1400);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(peopleHost(a, const CompanySettingsPage()));
    await tester.pumpAndSettle();
    expect(find.text('EITF Pvt'), findsOneWidget);
    await tester.tap(find.text('Policies'));
    await tester.pumpAndSettle();
    expect(find.text('POSH Policy'), findsOneWidget);
  });
}
