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
  const ReportData({required this.rows, this.note, this.title, this.columnLabels = const {}, this.columnOrder = const [], this.columnTypes = const {}, this.totals});

  /// Server column type per key: text / number / money / date.
  final Map<String, String> columnTypes;
  final List<Map<String, dynamic>> rows;
  final String? note;
  final String? title;

  /// Server-declared columns (`columns: [{key,label,type}]`), when the report provides them.
  final Map<String, String> columnLabels;
  final List<String> columnOrder;

  /// Server totals row (`totals: {key: value|null}`), shown under the table.
  final Map<String, dynamic>? totals;

  String labelFor(String key) => columnLabels[key] ?? key;

  List<String> get columns {
    if (columnOrder.isNotEmpty) return columnOrder;
    final cols = <String>[];
    for (final r in rows.take(50)) {
      for (final k in r.keys) {
        if (!cols.contains(k)) cols.add(k);
      }
    }
    return cols;
  }

  /// Tolerant parse for attendance reports: `{rows: [...]}`, a bare list, or
  /// the first list of objects found in the body.
  static ReportData parseLoose(Object? body) {
    if (body is List) return ReportData(rows: asMapList(body));
    if (body is Map) {
      final j = body.cast<String, dynamic>();
      if (j['rows'] is List) return ReportData.fromJson(j);
      for (final e in j.entries) {
        if (e.value is List && (e.value as List).every((x) => x is Map)) {
          return ReportData(
              rows: asMapList(e.value),
              note: j['note'] as String?,
              title: j['title'] as String?);
        }
      }
    }
    return const ReportData(rows: []);
  }

  factory ReportData.fromJson(Map<String, dynamic> j) {
    final defs = j['columns'] is List ? asMapList(j['columns']) : const <Map<String, dynamic>>[];
    final notes = j['notes'] is List ? (j['notes'] as List).whereType<String>().join('  ·  ') : null;
    return ReportData(
      rows: asMapList(j['rows']),
      note: (j['note'] as String?) ?? (notes == null || notes.isEmpty ? null : notes),
      title: j['title'] as String?,
      columnOrder: [for (final c in defs) if (c['key'] is String) c['key'] as String],
      columnLabels: {for (final c in defs) if (c['key'] is String) c['key'] as String: (c['label'] ?? c['key']).toString()},
      columnTypes: {for (final c in defs) if (c['key'] is String) c['key'] as String: (c['type'] ?? 'text').toString()},
      totals: j['totals'] is Map ? (j['totals'] as Map).cast<String, dynamic>() : null,
    );
  }
}

/// Attendance & payroll report kinds served by `reports/attendance/{kind}`.
const attendanceReportKinds = <(String, String)>[
  ('daily', 'Daily attendance'),
  ('monthly', 'Monthly attendance'),
  ('employee', 'Employee-wise'),
  ('present-absent', 'Present / Absent'),
  ('late-marks', 'Late marks'),
  ('half-days', 'Half days'),
  ('leave', 'Leave'),
  ('holidays', 'Holidays'),
  ('overtime', 'Overtime (not paid)'),
  ('payroll', 'Payroll'),
  ('deductions', 'Deductions'),
  ('annual', 'Annual'),
  ('salary-slip', 'Salary slip'),
  ('complete-payroll', 'Complete payroll'),
];

class AttendanceReportQuery {
  const AttendanceReportQuery({
    required this.kind,
    required this.year,
    required this.month,
    this.useRange = false,
    this.from,
    this.to,
    this.employeeId,
  });
  final String kind;
  final int year;
  final int month;
  final bool useRange;
  final String? from;
  final String? to;
  final String? employeeId;

  @override
  bool operator ==(Object other) =>
      other is AttendanceReportQuery &&
      other.kind == kind &&
      other.year == year &&
      other.month == month &&
      other.useRange == useRange &&
      other.from == from &&
      other.to == to &&
      other.employeeId == employeeId;

  @override
  int get hashCode =>
      Object.hash(kind, year, month, useRange, from, to, employeeId);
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

  /// Attendance & payroll report kinds (contract D).
  Map<String, dynamic> _aq(AttendanceReportQuery q) => {
        'year': q.year,
        if (q.useRange && q.from != null && q.to != null) ...{
          'from': q.from,
          'to': q.to,
        } else
          'month': q.month,
        'employeeId': ?q.employeeId,
      };

  Future<ReportData> loadAttendance(AttendanceReportQuery q) async =>
      ReportData.parseLoose(await api.get<Object?>(
          '/reports/attendance/${q.kind}',
          query: _aq(q)));

  /// [format]: `excel` | `pdf`.
  Future<DownloadedFile> exportAttendance(
      AttendanceReportQuery q, String format) {
    final ext = format == 'excel' ? 'xlsx' : 'pdf';
    return api.download('/reports/attendance/${q.kind}/export/$format',
        query: _aq(q), fallbackName: '${q.kind}.$ext');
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

final attendanceReportProvider = FutureProvider.autoDispose
    .family<ReportData, AttendanceReportQuery>(
        (ref, q) => ref.watch(reportsRepoProvider).loadAttendance(q));
