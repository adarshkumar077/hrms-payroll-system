import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../auth/data/auth_controller.dart';
import '../../payroll/data/payroll_models.dart';

/// A report family: `/reports/:kind` or `/balance-sheets/:kind`.
enum ReportBase {
  reports('reports', 'Report'),
  balanceSheets('balance-sheets', 'Balance sheet');

  const ReportBase(this.path, this.label);
  final String path;
  final String label;
}

class ReportDef {
  const ReportDef(this.base, this.kind, this.label, this.hint);
  final ReportBase base;
  final String kind;
  final String label;
  final String hint;
  String get key => '${base.path}/$kind';
}

const reportCatalog = <ReportDef>[
  ReportDef(ReportBase.reports, 'attendance', 'Attendance', 'Day status for a month'),
  ReportDef(ReportBase.reports, 'leave', 'Leave', 'Leave applications by year'),
  ReportDef(ReportBase.reports, 'payroll', 'Payroll', 'Run lines (gross / net)'),
  ReportDef(ReportBase.reports, 'employee', 'Employee master', 'Directory and status'),
  ReportDef(ReportBase.reports, 'department', 'Department', 'Active headcount'),
  ReportDef(ReportBase.reports, 'cost', 'Cost / CTC', 'Active salary structures'),
  ReportDef(ReportBase.reports, 'compliance', 'Compliance', 'PF / PT from payroll'),
  ReportDef(ReportBase.reports, 'audit', 'Audit log', 'Recent audit actions'),
  ReportDef(ReportBase.reports, 'reimbursement', 'Reimbursements', 'Claims and payouts'),
  ReportDef(ReportBase.reports, 'esd', 'ESD / Deposit', 'Employee security deposits'),
  ReportDef(ReportBase.balanceSheets, 'leave', 'Leave balance', 'Per employee'),
  ReportDef(ReportBase.balanceSheets, 'salary', 'Salary balance', 'Per employee'),
  ReportDef(ReportBase.balanceSheets, 'deposit', 'ESD deposit', 'Per employee'),
  ReportDef(ReportBase.balanceSheets, 'loan', 'Loan', 'Per employee'),
  ReportDef(ReportBase.balanceSheets, 'advance', 'Advance', 'Per employee'),
  ReportDef(ReportBase.balanceSheets, 'overtime', 'Overtime (OD/HD)', 'Per employee'),
  ReportDef(ReportBase.balanceSheets, 'incentive', 'Incentive', 'Per employee'),
  ReportDef(ReportBase.balanceSheets, 'fnf', 'F&F settlements', 'Per employee'),
];

class ReportData {
  const ReportData({required this.rows, this.note, this.title});
  final List<Map<String, dynamic>> rows;
  final String? note;
  final String? title;

  List<String> get columns {
    final cols = <String>[];
    for (final r in rows.take(50)) {
      for (final k in r.keys) {
        if (!cols.contains(k)) cols.add(k);
      }
    }
    return cols;
  }

  factory ReportData.fromJson(Map<String, dynamic> j) => ReportData(
        rows: asMapList(j['rows']),
        note: j['note'] as String?,
        title: j['title'] as String?,
      );
}

typedef ReportQuery = ({ReportBase base, String kind, int year, int month});

class ReportsRepository {
  ReportsRepository(this.api);
  final ApiClient api;

  Map<String, dynamic> _q(int year, int month) => {'year': year, 'month': month};

  Future<ReportData> load(ReportBase base, String kind,
          {required int year, required int month}) async =>
      ReportData.fromJson(await api.get<Map<String, dynamic>>(
          '/${base.path}/$kind',
          query: _q(year, month)));

  /// [format]: `excel` (xlsx), `csv`, `pdf` (print-ready HTML).
  Future<DownloadedFile> export(ReportBase base, String kind, String format,
      {required int year, required int month}) {
    final ext = switch (format) { 'excel' => 'xlsx', 'pdf' => 'html', _ => format };
    return api.download('/${base.path}/$kind/export/$format',
        query: _q(year, month), fallbackName: '$kind.$ext');
  }

  /// Emails the report to the caller. Returns the masked address.
  Future<String?> email(ReportBase base, String kind,
      {required int year, required int month}) async {
    final r = await api.post<Map<String, dynamic>>(
        '/${base.path}/$kind/export/email?year=$year&month=$month',
        body: {});
    return r['sentTo'] as String?;
  }
}

final reportsRepoProvider =
    Provider((ref) => ReportsRepository(ref.watch(apiClientProvider)));

final reportDataProvider = FutureProvider.autoDispose
    .family<ReportData, ReportQuery>((ref, q) => ref
        .watch(reportsRepoProvider)
        .load(q.base, q.kind, year: q.year, month: q.month));
