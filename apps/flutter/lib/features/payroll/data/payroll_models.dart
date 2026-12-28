import '../../../core/util/format.dart';

Map<String, dynamic> asMap(Object? v) =>
    v is Map ? v.cast<String, dynamic>() : <String, dynamic>{};

List<Map<String, dynamic>> asMapList(Object? v) =>
    v is List ? v.whereType<Map>().map((e) => e.cast<String, dynamic>()).toList() : [];

/// One earning or deduction on a payslip (`{code, name, amount}`).
class PayItem {
  const PayItem({required this.code, required this.name, required this.amount});
  final String code;
  final String name;
  final num amount;

  factory PayItem.fromJson(Map<String, dynamic> j) => PayItem(
        code: (j['code'] ?? '') as String,
        name: (j['name'] ?? j['code'] ?? '') as String,
        amount: toNum(j['amount']),
      );

  static List<PayItem> list(Object? v) =>
      asMapList(v).map(PayItem.fromJson).toList();
}

class EmployeeRef {
  const EmployeeRef({
    required this.code,
    required this.name,
    this.department,
    this.id,
  });
  final String? id;
  final String code;
  final String name;
  final String? department;

  factory EmployeeRef.fromJson(Map<String, dynamic> j) => EmployeeRef(
        id: j['id'] as String?,
        code: (j['employeeCode'] ?? '') as String,
        name: [j['firstName'], j['lastName']]
            .where((e) => e is String && e.isNotEmpty)
            .join(' '),
        department: j['department'] as String?,
      );
}

/// A payroll line == a payslip.
class PayrollLine {
  const PayrollLine({
    required this.id,
    required this.gross,
    required this.totalDeductions,
    required this.net,
    required this.earnings,
    required this.deductions,
    this.lopDays = 0,
    this.attendanceDays,
    this.paidAt,
    this.paidAmount,
    this.employee,
    this.year,
    this.month,
    this.runStatus,
    this.runId,
  });

  final String id;
  final num gross;
  final num totalDeductions;
  final num net;
  final List<PayItem> earnings;
  final List<PayItem> deductions;
  final num lopDays;
  final num? attendanceDays;
  final DateTime? paidAt;
  final num? paidAmount;
  final EmployeeRef? employee;

  /// Set when the API embedded `payrollRun`.
  final int? year;
  final int? month;
  final String? runStatus;
  final String? runId;

  bool get isPaid => paidAt != null;

  /// Amount of the deduction with [code] (PF, ESI, PT, TDS, ESD, LOP ...).
  num deduction(String code) => deductions
      .where((d) => d.code.toUpperCase() == code)
      .fold<num>(0, (s, d) => s + d.amount);

  factory PayrollLine.fromJson(Map<String, dynamic> j,
      {int? year, int? month, String? runStatus, String? runId}) {
    final run = j['payrollRun'] is Map ? asMap(j['payrollRun']) : null;
    return PayrollLine(
      id: j['id'] as String,
      gross: toNum(j['grossEarnings']),
      totalDeductions: toNum(j['totalDeductions']),
      net: toNum(j['netPay']),
      earnings: PayItem.list(j['earningsJson']),
      deductions: PayItem.list(j['deductionsJson']),
      lopDays: toNum(j['lopDays']),
      attendanceDays:
          j['attendanceDays'] == null ? null : toNum(j['attendanceDays']),
      paidAt: parseDate(j['paidAt']),
      paidAmount: j['paidAmount'] == null ? null : toNum(j['paidAmount']),
      employee: j['employee'] is Map
          ? EmployeeRef.fromJson(asMap(j['employee']))
          : null,
      year: year ?? (run?['year'] as num?)?.toInt(),
      month: month ?? (run?['month'] as num?)?.toInt(),
      runStatus: runStatus ?? run?['status'] as String?,
      runId: runId ?? run?['id'] as String?,
    );
  }

  PayrollLine copyWithPaid(DateTime at, num amount) => PayrollLine(
        id: id,
        gross: gross,
        totalDeductions: totalDeductions,
        net: net,
        earnings: earnings,
        deductions: deductions,
        lopDays: lopDays,
        attendanceDays: attendanceDays,
        paidAt: at,
        paidAmount: amount,
        employee: employee,
        year: year,
        month: month,
        runStatus: runStatus,
        runId: runId,
      );
}

class PayrollRun {
  const PayrollRun({
    required this.id,
    required this.year,
    required this.month,
    required this.status,
    this.generatedAt,
    this.approvedAt,
    this.lineCount,
    this.lines = const [],
  });

  final String id;
  final int year;
  final int month;
  final String status;
  final DateTime? generatedAt;
  final DateTime? approvedAt;
  final int? lineCount;
  final List<PayrollLine> lines;

  bool get isFinal => status == 'APPROVED' || status == 'LOCKED';
  String get periodLabel => monthLabel(year, month);

  num get totalGross => lines.fold<num>(0, (s, l) => s + l.gross);
  num get totalDeductions => lines.fold<num>(0, (s, l) => s + l.totalDeductions);
  num get totalNet => lines.fold<num>(0, (s, l) => s + l.net);

  factory PayrollRun.fromJson(Map<String, dynamic> j) {
    final year = (j['year'] as num).toInt();
    final month = (j['month'] as num).toInt();
    final status = (j['status'] ?? '') as String;
    final lines = asMapList(j['lines'])
        .map((l) => PayrollLine.fromJson(l,
            year: year, month: month, runStatus: status, runId: j['id'] as String))
        .toList();
    return PayrollRun(
      id: j['id'] as String,
      year: year,
      month: month,
      status: status,
      generatedAt: parseDate(j['generatedAt']),
      approvedAt: parseDate(j['approvedAt']),
      lineCount: (asMap(j['_count'])['lines'] as num?)?.toInt() ??
          (j['lines'] is List ? lines.length : null),
      lines: lines,
    );
  }
}

class ExportIssue {
  const ExportIssue(this.code, this.name);
  final String code;
  final String name;
  @override
  String toString() => '$code $name'.trim();
}

class ExportValidation {
  const ExportValidation({
    this.missingUan = const [],
    this.missingEsicNumber = const [],
    this.missingPan = const [],
    this.missingBank = const [],
  });
  final List<ExportIssue> missingUan;
  final List<ExportIssue> missingEsicNumber;
  final List<ExportIssue> missingPan;
  final List<ExportIssue> missingBank;

  bool get isClean => missingUan.isEmpty &&
      missingEsicNumber.isEmpty &&
      missingPan.isEmpty &&
      missingBank.isEmpty;

  factory ExportValidation.fromJson(Map<String, dynamic> j) {
    List<ExportIssue> l(String k) => asMapList(j[k])
        .map((e) => ExportIssue(
            (e['employeeCode'] ?? '') as String, (e['name'] ?? '') as String))
        .toList();
    return ExportValidation(
      missingUan: l('missingUan'),
      missingEsicNumber: l('missingEsicNumber'),
      missingPan: l('missingPan'),
      missingBank: l('missingBank'),
    );
  }
}

class TaxOpeningRow {
  const TaxOpeningRow({
    required this.id,
    required this.employeeCode,
    required this.name,
    required this.taxableGross,
    required this.tdsDeducted,
    required this.professionalTax,
    this.source,
  });
  final String id;
  final String employeeCode;
  final String name;
  final num taxableGross;
  final num tdsDeducted;
  final num professionalTax;
  final String? source;

  factory TaxOpeningRow.fromJson(Map<String, dynamic> j) => TaxOpeningRow(
        id: (j['id'] ?? '') as String,
        employeeCode: (j['employeeCode'] ?? '') as String,
        name: (j['name'] ?? '') as String,
        taxableGross: toNum(j['taxableGross']),
        tdsDeducted: toNum(j['tdsDeducted']),
        professionalTax: toNum(j['professionalTax']),
        source: j['source'] as String?,
      );
}

class TaxOpeningResult {
  const TaxOpeningResult({
    required this.saved,
    required this.valid,
    required this.errorCount,
    required this.errors,
    this.approvedRunsThisFy = 0,
  });
  final bool saved;
  final int valid;
  final int errorCount;
  final int approvedRunsThisFy;
  final List<String> errors;

  factory TaxOpeningResult.fromJson(Map<String, dynamic> j) {
    final s = asMap(j['summary']);
    final errs = asMapList(j['errors']);
    return TaxOpeningResult(
      saved: j['saved'] == true,
      valid: (s['valid'] as num?)?.toInt() ?? 0,
      errorCount: (s['errors'] as num?)?.toInt() ?? errs.length,
      approvedRunsThisFy: (s['approvedRunsThisFy'] as num?)?.toInt() ?? 0,
      errors: errs
          .map((e) =>
              'Row ${e['row']}${(e['employeeCode'] ?? '') != '' ? ' (${e['employeeCode']})' : ''}: ${e['message']}')
          .toList(),
    );
  }
}

class StatutoryRules {
  const StatutoryRules({
    required this.financialYear,
    required this.currentFinancialYear,
    required this.availableYears,
    required this.source,
    required this.verifyWithCa,
    required this.rules,
  });
  final String financialYear;
  final String currentFinancialYear;
  final List<String> availableYears;
  final String source;
  final bool verifyWithCa;
  final Map<String, dynamic> rules;

  factory StatutoryRules.fromJson(Map<String, dynamic> j) => StatutoryRules(
        financialYear: (j['financialYear'] ?? '') as String,
        currentFinancialYear: (j['currentFinancialYear'] ?? '') as String,
        availableYears: (j['availableYears'] as List? ?? const [])
            .map((e) => e.toString())
            .toList(),
        source: (j['source'] ?? '') as String,
        verifyWithCa: j['verifyWithCA'] == true,
        rules: asMap(j['rules']),
      );
}

/// Row of `GET /employees/:id/payroll-history`.
class PayrollHistoryEntry {
  const PayrollHistoryEntry({
    required this.id,
    required this.year,
    required this.month,
    required this.status,
    required this.gross,
    required this.net,
    required this.pf,
    required this.tds,
    required this.esi,
    required this.pt,
    required this.deposit,
  });
  final String id;
  final int year;
  final int month;
  final String status;
  final num gross;
  final num net;
  final num pf;
  final num tds;
  final num esi;
  final num pt;
  final num deposit;

  factory PayrollHistoryEntry.fromJson(Map<String, dynamic> j) =>
      PayrollHistoryEntry(
        id: (j['id'] ?? '') as String,
        year: (j['year'] as num?)?.toInt() ?? 0,
        month: (j['month'] as num?)?.toInt() ?? 0,
        status: (j['status'] ?? '') as String,
        gross: toNum(j['grossSalary']),
        net: toNum(j['netSalary'] ?? j['netPay']),
        pf: toNum(j['pf']),
        tds: toNum(j['tds']),
        esi: toNum(j['esi']),
        pt: toNum(j['professionalTax']),
        deposit: toNum(j['deposit']),
      );
}
