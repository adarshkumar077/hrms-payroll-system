import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:eitf_hrms/core/api/api_client.dart';
import 'package:eitf_hrms/core/api/api_error.dart';
import 'package:eitf_hrms/core/api/token_store.dart';
import 'package:eitf_hrms/features/payroll/data/payroll_repository.dart';
import 'package:eitf_hrms/features/reports/data/reports_repository.dart';
import 'package:flutter_test/flutter_test.dart';

import 'api_client_test.dart' show FakeAdapter;

/// Returns raw text with headers (for file downloads).
class RawAdapter implements HttpClientAdapter {
  RawAdapter(this.status, this.body, this.headers);
  final int status;
  final String body;
  final Map<String, List<String>> headers;
  final List<RequestOptions> requests = [];

  @override
  Future<ResponseBody> fetch(
      RequestOptions o, Stream<Uint8List>? s, Future<void>? c) async {
    requests.add(o);
    return ResponseBody.fromBytes(utf8.encode(body), status, headers: headers);
  }

  @override
  void close({bool force = false}) {}
}

ApiClient clientFor(HttpClientAdapter a) => ApiClient.create(
    tokens: MemoryTokenStore()..accessToken = 'T',
    adapter: a,
    baseUrl: 'http://x/api/v1',
    isWeb: false);

Map<String, dynamic> lineJson() => {
      'id': 'l1',
      'grossEarnings': 50000,
      'totalDeductions': 7000,
      'netPay': 43000,
      'lopDays': 1,
      'attendanceDays': 25,
      'earningsJson': [
        {'code': 'BASIC', 'name': 'Basic', 'amount': 30000},
        {'code': 'HRA', 'name': 'HRA', 'amount': 20000},
      ],
      'deductionsJson': [
        {'code': 'PF', 'name': 'Provident Fund', 'amount': 1800},
        {'code': 'PT', 'name': 'Professional Tax', 'amount': 200},
        {'code': 'TDS', 'name': 'TDS', 'amount': 5000},
      ],
      'employee': {'employeeCode': 'E1', 'firstName': 'Asha', 'lastName': 'Rao'},
    };

void main() {
  test('runs parses list with _count', () async {
    final a = FakeAdapter((o) async => (
          200,
          [
            {
              'id': 'r1',
              'year': 2026,
              'month': 4,
              'status': 'REVIEW',
              '_count': {'lines': 3}
            }
          ]
        ));
    final runs = await PayrollRepository(clientFor(a)).runs();
    expect(a.requests.single.path, '/payroll/runs');
    expect(runs.single.lineCount, 3);
    expect(runs.single.isFinal, false);
  });

  test('run detail parses lines and totals', () async {
    final a = FakeAdapter((o) async => (
          200,
          {
            'id': 'r1',
            'year': 2026,
            'month': 4,
            'status': 'LOCKED',
            'lines': [lineJson(), lineJson()..['id'] = 'l2']
          }
        ));
    final run = await PayrollRepository(clientFor(a)).run('r1');
    expect(run.isFinal, true);
    expect(run.lines.length, 2);
    expect(run.totalNet, 86000);
    expect(run.lines.first.deduction('PF'), 1800);
    expect(run.lines.first.employee!.name, 'Asha Rao');
    expect(run.lines.first.year, 2026);
  });

  test('generate / approve / markPaid hit the right routes', () async {
    final a = FakeAdapter((o) async => (
          200,
          {'id': 'r1', 'year': 2026, 'month': 5, 'status': 'REVIEW', 'lines': []}
        ));
    final repo = PayrollRepository(clientFor(a));
    await repo.generate(2026, 5);
    await repo.approve('r1');
    await repo.markPaid('l1');
    expect(a.requests.map((r) => '${r.method} ${r.path}').toList(), [
      'POST /payroll/generate',
      'POST /payroll/runs/r1/approve',
      'POST /payroll/lines/l1/paid',
    ]);
    expect(a.requests.first.data, {'year': 2026, 'month': 5});
  });

  test('tax opening save sends dryRun and parses errors', () async {
    final a = FakeAdapter((o) async => (
          200,
          {
            'saved': false,
            'summary': {
              'rows': 2,
              'valid': 1,
              'errors': 1,
              'approvedRunsThisFy': 0
            },
            'errors': [
              {'row': 2, 'employeeCode': 'X', 'message': 'Unknown employee'}
            ]
          }
        ));
    final r = await PayrollRepository(clientFor(a)).saveTaxOpening(
        fy: '2026-27', source: 'old payroll', rows: [], dryRun: true);
    expect(a.requests.single.method, 'PUT');
    expect((a.requests.single.data as Map)['dryRun'], true);
    expect(r.saved, false);
    expect(r.errors.single, contains('Unknown employee'));
  });

  test('export download keeps filename and headers', () async {
    final a = RawAdapter(200, 'ecr-data', {
      'content-disposition': ['attachment; filename="pf_ecr_2026-04.txt"'],
      'content-type': ['text/plain'],
      'x-missing-uan': ['2'],
    });
    final f = await PayrollRepository(clientFor(a)).exportRun('r1', 'pf-ecr');
    expect(f.filename, 'pf_ecr_2026-04.txt');
    expect(utf8.decode(f.bytes), 'ecr-data');
    expect(f.headers['x-missing-uan'], '2');
  });

  test('download error surfaces server message', () async {
    final a = RawAdapter(
        400,
        jsonEncode({
          'statusCode': 400,
          'message':
              'Exports are available only for APPROVED or LOCKED payroll runs'
        }),
        {
          'content-type': ['application/json']
        });
    expect(
      PayrollRepository(clientFor(a)).exportRun('r1', 'bank'),
      throwsA(isA<ApiError>()
          .having((e) => e.message, 'message', contains('only for APPROVED'))),
    );
  });

  test('my payslips and history', () async {
    final a = FakeAdapter((o) async {
      if (o.path == '/me/payslips') {
        return (
          200,
          [
            lineJson()
              ..['payrollRun'] = {
                'id': 'r1',
                'year': 2026,
                'month': 3,
                'status': 'LOCKED'
              }
          ]
        );
      }
      return (
        200,
        [
          {
            'id': 'l1',
            'month': 3,
            'year': 2026,
            'status': 'LOCKED',
            'grossSalary': 50000,
            'pf': 1800,
            'tds': 5000,
            'netSalary': 43000
          }
        ]
      );
    });
    final repo = PayrollRepository(clientFor(a));
    final slips = await repo.myPayslips();
    expect(slips.single.month, 3);
    expect(slips.single.runStatus, 'LOCKED');
    final h = await repo.payrollHistory('e1');
    expect(a.requests.last.path, '/employees/e1/payroll-history');
    expect(h.single.net, 43000);
  });

  test('reports load sends only year/month and parses rows', () async {
    final a = FakeAdapter((o) async => (
          200,
          {
            'rows': [
              {'employeeCode': 'E1', 'netPay': 10}
            ],
            'note': 'n'
          }
        ));
    final d = await ReportsRepository(clientFor(a))
        .load(ReportBase.balanceSheets, 'leave', year: 2026, month: 4);
    expect(a.requests.single.path, '/balance-sheets/leave');
    expect(a.requests.single.queryParameters, {'year': 2026, 'month': 4});
    expect(d.columns, ['employeeCode', 'netPay']);
  });
}
