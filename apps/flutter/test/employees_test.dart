import 'package:eitf_hrms/core/api/api_client.dart';
import 'package:eitf_hrms/core/api/api_error.dart';
import 'package:eitf_hrms/core/api/token_store.dart';
import 'package:eitf_hrms/features/employees/data/employee_validation.dart';
import 'package:eitf_hrms/features/employees/data/employees_repository.dart';
import 'package:eitf_hrms/features/employees/presentation/employee_form_page.dart';
import 'package:eitf_hrms/features/employees/presentation/employee_import_page.dart';
import 'package:eitf_hrms/features/employees/presentation/employee_salary_tab.dart';
import 'package:eitf_hrms/features/employees/presentation/employees_page.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

import 'api_client_test.dart' show FakeAdapter;
import 'people_test_utils.dart';

EmployeesRepository repo(FakeAdapter a) => EmployeesRepository(ApiClient.create(
    tokens: MemoryTokenStore()..accessToken = 'A',
    adapter: a,
    baseUrl: 'http://x/api/v1',
    isWeb: false));

final listBody = {
  'total': 2,
  'page': 1,
  'pageSize': 20,
  'items': [
    {
      'id': 'e1',
      'employeeCode': 'EITF001',
      'firstName': 'Asha',
      'lastName': 'Rao',
      'email': 'asha@x.com',
      'department': 'Ops',
      'designation': 'Lead',
      'status': 'ACTIVE',
      'isActive': true,
    },
    {
      'id': 'e2',
      'employeeCode': 'EITF002',
      'firstName': 'Ravi',
      'lastName': null,
      'status': 'RESIGNED',
      'isActive': false,
    },
  ],
};

void main() {
  group('EmployeesRepository', () {
    test('list sends filters, defaults to active only', () async {
      final a = FakeAdapter((o) async => (200, listBody));
      final page = await repo(a).list(const EmployeeQuery(
          search: ' asha ', status: 'ACTIVE', page: 2, department: 'Ops'));
      final q = a.requests.single.queryParameters;
      expect(q, {
        'search': 'asha',
        'department': 'Ops',
        'status': 'ACTIVE',
        'isActive': 'true',
        'page': '2',
        'pageSize': '20',
      });
      expect(page.total, 2);
      expect(page.items.first.fullName, 'Asha Rao');
    });

    test('showInactive omits isActive', () async {
      final a = FakeAdapter((o) async => (200, listBody));
      await repo(a).list(const EmployeeQuery(showInactive: true));
      expect(a.requests.single.queryParameters.containsKey('isActive'), false);
    });

    test('create surfaces unique mobile error', () async {
      final a = FakeAdapter((o) async => (
            400,
            {'statusCode': 400, 'message': 'Mobile already used by employee X'}
          ));
      await expectLater(
        repo(a).create({'firstName': 'A'}),
        throwsA(isA<ApiError>()
            .having((e) => e.message, 'message', contains('Mobile'))),
      );
      expect(fieldForServerError('Mobile already used by employee X'), 'mobile');
    });

    test('status change body and check-code', () async {
      final a = FakeAdapter((o) async => o.path.contains('check-code')
          ? (200, {'available': false, 'employeeCode': 'X'})
          : (200, {'id': 'e1'}));
      final r = repo(a);
      expect(await r.codeAvailable('X', excludeId: 'e1'), false);
      expect(a.requests.last.queryParameters, {'code': 'X', 'excludeId': 'e1'});
      await r.changeStatus('e1', 'RESIGNED', reason: 'left');
      expect(a.requests.last.method, 'PATCH');
      expect(a.requests.last.data, {'status': 'RESIGNED', 'reason': 'left'});
    });

    test('import preview uploads multipart and parses summary', () async {
      final a = FakeAdapter((o) async => (
            201,
            {
              'jobId': 'j1',
              'summary': {'totalRows': 2, 'ready': 1, 'existing': 0, 'errors': 1},
              'canImport': false,
              'unknownColumns': ['foo'],
              'rows': [
                {
                  'row': 2,
                  'employeeCode': 'E9',
                  'name': 'Z',
                  'status': 'error',
                  'errors': [
                    {'field': 'mobile', 'message': 'bad'}
                  ]
                }
              ]
            }
          ));
      final p = await repo(a).importPreview([1, 2, 3], 'a.xlsx');
      expect(a.requests.single.path, '/employee-import/preview');
      expect(a.requests.single.data.runtimeType.toString(), 'FormData');
      expect(p.errors, 1);
      expect(p.canImport, false);
      expect(p.rows.single.errors.single.message, 'bad');
      expect(buildErrorReportCsv(p), contains('"mobile","bad"'));
    });
  });

  group('validation', () {
    test('mobile rules', () {
      expect(isValidMobile('9876543210'), true);
      expect(isValidMobile('1234567890'), false);
      expect(isValidMobile('98765'), false);
      expect(sanitizeMobile('98-76 54321012345'), '9876543210');
    });

    test('payroll body only has DTO keys', () {
      final b = buildPayrollBody(
        gross: 50000,
        salaryType: 'MONTHLY',
        effectiveFrom: '2026-12-01',
        workingDays: 31,
        allowances: {'basic': 25000},
        customAllowances: [
          {'name': 'Phone', 'amount': 500},
          {'name': ' ', 'amount': 1}
        ],
        deductions: {
          'pf': {'enabled': true, 'mode': 'statutory', 'junk': 1},
        },
        taxRegime: 'NEW',
        declared: 0,
        ptState: 'MH',
      );
      expect((b['allowances'] as Map)['custom'], hasLength(1));
      expect(((b['deductions'] as Map)['pf'] as Map).containsKey('junk'), false);
      expect(b.containsKey('oldRegimeDeclaredDeductions'), false);
    });
  });

  group('widgets', () {
    testWidgets('list renders rows with status and add button', (tester) async {
      final a = FakeAdapter((o) async => (200, listBody));
      tester.view.physicalSize = const Size(1200, 900);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);
      await tester.pumpWidget(peopleHost(a, const EmployeesPage()));
      await tester.pumpAndSettle();
      expect(find.text('EITF001'), findsOneWidget);
      expect(find.text('Asha Rao'), findsOneWidget);
      expect(find.text('RESIGNED'), findsOneWidget);
      expect(find.text('Add employee'), findsOneWidget);
    });

    testWidgets('phone layout shows cards', (tester) async {
      final a = FakeAdapter((o) async => (200, listBody));
      tester.view.physicalSize = const Size(400, 900);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);
      await tester.pumpWidget(peopleHost(a, const EmployeesPage()));
      await tester.pumpAndSettle();
      expect(find.textContaining('Asha Rao'), findsOneWidget);
    });

    testWidgets('list shows API error', (tester) async {
      final a = FakeAdapter(
          (o) async => (403, {'statusCode': 403, 'message': 'Forbidden'}));
      await tester.pumpWidget(peopleHost(a, const EmployeesPage()));
      await tester.pumpAndSettle();
      expect(find.text('Forbidden'), findsOneWidget);
    });

    testWidgets('ADMIN sees no add button', (tester) async {
      final a = FakeAdapter((o) async => (200, listBody));
      await tester.pumpWidget(
          peopleHost(a, const EmployeesPage(), roles: const ['ADMIN']));
      await tester.pumpAndSettle();
      expect(find.text('Add employee'), findsNothing);
    });

    testWidgets('create form validates and sends nothing', (tester) async {
      final a = FakeAdapter((o) async => (200, {}));
      tester.view.physicalSize = const Size(1000, 2400);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);
      await tester.pumpWidget(peopleHost(a, const EmployeeFormPage()));
      await tester.tap(find.text('Create employee'));
      await tester.pump();
      expect(find.text('Employee Code is required.'), findsOneWidget);
      expect(find.text('First name is required.'), findsOneWidget);
      expect(find.text('Email is required.'), findsOneWidget);
      expect(find.text(kMobileMessage), findsOneWidget);
      expect(find.text('Gender is required.'), findsOneWidget);
      expect(find.text('Password is required.'), findsOneWidget);
      expect(a.requests, isEmpty);
    });

    testWidgets('server mobile error is shown on the field', (tester) async {
      final a = FakeAdapter((o) async {
        if (o.path.contains('check-code')) return (200, {'available': true});
        return (
          400,
          {'statusCode': 400, 'message': 'Mobile already registered to X'}
        );
      });
      tester.view.physicalSize = const Size(1000, 2400);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);
      await tester.pumpWidget(peopleHost(a, const EmployeeFormPage()));
      Future<void> type(String label, String v) async =>
          tester.enterText(find.widgetWithText(TextFormField, label), v);
      await type('Employee Code *', 'EITF010');
      await type('First name *', 'Neha');
      await type('Email *', 'neha@x.com');
      await type('Mobile *', '9876543210');
      await type('Password *', 'Secret123');
      await type('Confirm password *', 'Secret123');
      await tester.tap(find.byType(DropdownButtonFormField<String>).first);
      await tester.pumpAndSettle();
      await tester.tap(find.text('Female').last);
      await tester.pumpAndSettle();
      await tester.tap(find.text('Create employee'));
      await tester.pumpAndSettle();
      expect(find.text('Mobile already registered to X'), findsWidgets);
      final post = a.requests.firstWhere((r) => r.method == 'POST');
      expect(post.data['mobile'], '9876543210');
      expect(post.data['createLogin'], true);
    });
  });
}
