import 'attendance_models.dart';
import '../../../core/util/dates.dart';
import '../../../core/util/format.dart';

Map<String, dynamic> _map(Object? v) =>
    v is Map ? v.cast<String, dynamic>() : const {};

List<Map<String, dynamic>> _maps(Object? v) =>
    v is List ? [for (final e in v) if (e is Map) e.cast<String, dynamic>()] : const [];

int _int(Object? v) => numOrNull(v)?.toInt() ?? 0;

class NamedAmount {
  const NamedAmount(this.code, this.name, this.amount);
  final String code;
  final String name;
  final num? amount;

  static List<NamedAmount> list(Object? v) => [
        for (final m in _maps(v))
          NamedAmount('${m['code'] ?? ''}', '${m['name'] ?? m['code'] ?? ''}',
              numOrNull(m['amount']))
      ];
}

/// One calendar day of the month ledger (contract A).
class LedgerDay {
  const LedgerDay({
    required this.date,
    this.dayName = '',
    this.recordId,
    this.status = 'NONE',
    this.statusLabel = '',
    this.source,
    this.counted = true,
    this.holidayName,
    this.paid = true,
    this.fraction,
    this.earning,
    this.isLate = false,
    this.lateMinutes = 0,
    this.lateNo,
    this.lateConverted = false,
    this.override = false,
    this.checkInAt,
    this.checkOutAt,
    this.workMinutes,
    this.overtimeMinutes,
    this.open = false,
    this.missingCheckout = false,
    this.ulobNo,
    this.ulobPenaltyDays = 0,
  });

  final String date;
  final String dayName;
  final String? recordId;
  final String status;
  final String statusLabel;
  final String? source;
  final bool counted;
  final String? holidayName;
  final bool paid;
  final num? fraction;
  final num? earning;
  final bool isLate;
  final int lateMinutes;
  final int? lateNo;
  final bool lateConverted;

  /// Status set by an admin ("Set by admin").
  final bool override;
  final String? checkInAt;
  final String? checkOutAt;
  final num? workMinutes;
  final num? overtimeMinutes;
  final bool open;
  final bool missingCheckout;
  final int? ulobNo;
  final num ulobPenaltyDays;

  int get day => int.tryParse(date.length >= 10 ? date.substring(8, 10) : '') ?? 0;
  /// Human label; a day not counted yet (today before check-in, future) reads "Not checked in yet".
  String get label => statusLabel.isNotEmpty
      ? statusLabel
      : (status.isEmpty || status == AttStatus.none ? 'Not checked in yet' : AttStatus.label(status));

  factory LedgerDay.fromJson(Map<String, dynamic> j) => LedgerDay(
        date: dateKeyOf(j['date']),
        dayName: '${j['dayName'] ?? ''}',
        recordId: j['recordId'] as String?,
        status: '${j['status'] ?? 'NONE'}',
        statusLabel: '${j['statusLabel'] ?? ''}',
        source: j['source'] as String?,
        counted: j['counted'] != false,
        holidayName: j['holidayName'] as String?,
        paid: j['paid'] != false,
        fraction: numOrNull(j['fraction']),
        earning: numOrNull(j['earning']),
        isLate: j['isLate'] == true,
        lateMinutes: _int(j['lateMinutes']),
        lateNo: numOrNull(j['lateNo'])?.toInt(),
        lateConverted: j['lateConverted'] == true,
        override: j['override'] == true,
        checkInAt: j['checkInAt'] as String?,
        checkOutAt: j['checkOutAt'] as String?,
        workMinutes: numOrNull(j['workMinutes']),
        overtimeMinutes: numOrNull(j['overtimeMinutes']),
        open: j['open'] == true,
        missingCheckout: j['missingCheckout'] == true,
        ulobNo: numOrNull(j['ulobNo'])?.toInt(),
        ulobPenaltyDays: numOrNull(j['ulobPenaltyDays']) ?? 0,
      );
}

class LedgerEmployee {
  const LedgerEmployee(
      {required this.id, this.code = '', this.name = '', this.department, this.designation, this.joinedAt});
  final String id;
  final String code;
  final String name;
  final String? department;
  final String? designation;
  final String? joinedAt;

  factory LedgerEmployee.fromJson(Map<String, dynamic> j) => LedgerEmployee(
        id: '${j['id'] ?? ''}',
        code: '${j['code'] ?? j['employeeCode'] ?? ''}',
        name: '${j['name'] ?? ''}',
        department: j['department'] as String?,
        designation: j['designation'] as String?,
        joinedAt: j['joinedAt'] as String?,
      );
}

class LedgerEarnings {
  const LedgerEarnings({
    this.base,
    this.incentive,
    this.extra = const [],
    this.absentDeduction,
    this.halfDayDeduction,
    this.lateHalfDayDeduction,
    this.ulobDeduction,
  });
  final num? base;
  final num? incentive;
  final List<NamedAmount> extra;
  final num? absentDeduction;
  final num? halfDayDeduction;
  final num? lateHalfDayDeduction;
  final num? ulobDeduction;

  static LedgerEarnings? parse(Object? v) {
    if (v is! Map) return null;
    final j = v.cast<String, dynamic>();
    return LedgerEarnings(
      base: numOrNull(j['base']),
      incentive: numOrNull(j['incentive']),
      extra: NamedAmount.list(j['extra']),
      absentDeduction: numOrNull(j['absentDeduction']),
      halfDayDeduction: numOrNull(j['halfDayDeduction']),
      lateHalfDayDeduction: numOrNull(j['lateHalfDayDeduction']),
      ulobDeduction: numOrNull(j['ulobDeduction']),
    );
  }
}

class LedgerDeductions {
  const LedgerDeductions({
    this.pf,
    this.tds,
    this.esd,
    this.esi,
    this.pt,
    this.other = const [],
    this.otherTotal,
    this.tdsBasis,
  });
  final num? pf;
  final num? tds;
  final num? esd;
  final num? esi;
  final num? pt;
  final List<NamedAmount> other;
  final num? otherTotal;
  final String? tdsBasis;

  static LedgerDeductions? parse(Object? v) {
    if (v is! Map) return null;
    final j = v.cast<String, dynamic>();
    return LedgerDeductions(
      pf: numOrNull(j['pf']),
      tds: numOrNull(j['tds']),
      esd: numOrNull(j['esd']),
      esi: numOrNull(j['esi']),
      pt: numOrNull(j['pt']),
      other: NamedAmount.list(j['other']),
      otherTotal: numOrNull(j['otherTotal']),
      tdsBasis: j['tdsBasis']?.toString(),
    );
  }
}

class LedgerIncentive {
  const LedgerIncentive({this.eligible = false, this.amount, this.reasons = const []});
  final bool eligible;
  final num? amount;
  final List<String> reasons;

  static LedgerIncentive? parse(Object? v) {
    if (v is! Map) return null;
    final j = v.cast<String, dynamic>();
    return LedgerIncentive(
      eligible: j['eligible'] == true,
      amount: numOrNull(j['amount']),
      reasons: [for (final r in (j['reasons'] as List? ?? const [])) '$r'],
    );
  }
}

class UlobInfo {
  const UlobInfo({this.inWindow = 0, this.warning = false, this.windowMonths = 6});
  final int inWindow;
  final bool warning;
  final int windowMonths;

  static UlobInfo? parse(Object? v) {
    if (v is! Map) return null;
    final j = v.cast<String, dynamic>();
    return UlobInfo(
      inWindow: _int(j['inWindow']),
      warning: j['warning'] == true,
      windowMonths: numOrNull(j['windowMonths'])?.toInt() ?? 6,
    );
  }
}

/// Month ledger for one employee (GET attendance/ledger, contract A).
class EmployeeLedger {
  const EmployeeLedger({
    required this.employee,
    required this.year,
    required this.month,
    this.calendarDays = 0,
    this.grossMonthly,
    this.dailySalary,
    this.paidDays,
    this.unpaidDays,
    this.counts = const {},
    this.ulob,
    this.days = const [],
    this.earnings,
    this.incentive,
    this.deductions,
    this.totalEarnings,
    this.totalDeductions,
    this.netPayable,
  });

  final LedgerEmployee employee;
  final int year;
  final int month;
  final int calendarDays;
  final num? grossMonthly;
  final num? dailySalary;
  final num? paidDays;
  final num? unpaidDays;
  final Map<String, num> counts;
  final UlobInfo? ulob;
  final List<LedgerDay> days;
  final LedgerEarnings? earnings;
  final LedgerIncentive? incentive;
  final LedgerDeductions? deductions;
  final num? totalEarnings;
  final num? totalDeductions;
  final num? netPayable;

  num count(String k) => counts[k] ?? 0;

  /// True when no salary is configured: money is shown as "—".
  bool get hasSalary => grossMonthly != null;

  LedgerDay? dayOf(String date) {
    for (final d in days) {
      if (d.date == date) return d;
    }
    return null;
  }

  factory EmployeeLedger.fromJson(Map<String, dynamic> j) => EmployeeLedger(
        employee: LedgerEmployee.fromJson(_map(j['employee'])),
        year: _int(j['year']),
        month: _int(j['month']),
        calendarDays: _int(j['calendarDays']),
        grossMonthly: numOrNull(j['grossMonthly']),
        dailySalary: numOrNull(j['dailySalary']),
        paidDays: numOrNull(j['paidDays']),
        unpaidDays: numOrNull(j['unpaidDays']),
        counts: {
          for (final e in _map(j['counts']).entries)
            if (numOrNull(e.value) != null) e.key: numOrNull(e.value)!
        },
        ulob: UlobInfo.parse(j['ulob']),
        days: [for (final d in _maps(j['days'])) LedgerDay.fromJson(d)],
        earnings: LedgerEarnings.parse(j['earnings']),
        incentive: LedgerIncentive.parse(j['incentive']),
        deductions: LedgerDeductions.parse(j['deductions']),
        totalEarnings: numOrNull(j['totalEarnings']),
        totalDeductions: numOrNull(j['totalDeductions']),
        netPayable: numOrNull(j['netPayable']),
      );
}

/// One row of the audit history of a day (contract C).
class AuditEntry {
  const AuditEntry({this.id, this.action = '', this.note, this.createdAt, this.actorName});
  final String? id;
  final String action;
  final String? note;
  final String? createdAt;
  final String? actorName;

  factory AuditEntry.fromJson(Map<String, dynamic> j) => AuditEntry(
        id: j['id']?.toString(),
        action: '${j['action'] ?? ''}',
        note: j['note'] as String?,
        createdAt: j['createdAt'] as String?,
        actorName: j['actorName'] as String?,
      );
}

/// A punch with its location (maps link only exposed to admins by the API).
class PunchInfo {
  const PunchInfo({required this.type, this.at, this.mapsUrl, this.address});
  final String type; // IN | OUT
  final String? at;
  final String? mapsUrl;
  final String? address;

  factory PunchInfo.fromJson(Map<String, dynamic> j) {
    String? url = (j['mapsUrl'] ?? j['googleMapsUrl'] ?? j['maps_url']) as String?;
    final lat = numOrNull(j['latitude'] ?? j['lat']);
    final lng = numOrNull(j['longitude'] ?? j['lng']);
    if ((url == null || url.isEmpty) && lat != null && lng != null) {
      url = 'https://www.google.com/maps?q=$lat,$lng';
    }
    return PunchInfo(
      type: '${j['punchType'] ?? j['type'] ?? ''}'.toUpperCase(),
      at: (j['punchedAt'] ?? j['at'] ?? j['createdAt']) as String?,
      mapsUrl: url,
      address: j['address'] as String?,
    );
  }
}

/// GET attendance/records/{employeeId}/{date}.
class RecordDetail {
  const RecordDetail({
    required this.employeeId,
    required this.employeeName,
    required this.date,
    this.status,
    this.checkInAt,
    this.checkOutAt,
    this.isLate = false,
    this.lateMinutes = 0,
    this.statusOverride = false,
    this.missingCheckout = false,
    this.note,
    this.checkInMapsUrl,
    this.checkOutMapsUrl,
    this.punches = const [],
    this.auditLogs = const [],
  });

  final String employeeId;
  final String employeeName;
  final String date;
  final String? status;
  final String? checkInAt;
  final String? checkOutAt;
  final bool isLate;
  final int lateMinutes;
  final bool statusOverride;
  final bool missingCheckout;
  final String? note;
  final String? checkInMapsUrl;
  final String? checkOutMapsUrl;
  final List<PunchInfo> punches;
  final List<AuditEntry> auditLogs;

  factory RecordDetail.fromJson(Map<String, dynamic> j, {String date = ''}) {
    final emp = _map(j['employee']);
    final rec = _map(j['record']);
    final punches = [for (final p in _maps(j['punches'])) PunchInfo.fromJson(p)];
    String? mapsFor(String type, String key) {
      final direct = (rec[key] ?? j[key]) as String?;
      if (direct != null && direct.isNotEmpty) return direct;
      for (final p in punches.reversed) {
        if (p.type == type && (p.mapsUrl ?? '').isNotEmpty) return p.mapsUrl;
      }
      return null;
    }

    final first = '${emp['firstName'] ?? ''} ${emp['lastName'] ?? ''}'.trim();
    return RecordDetail(
      employeeId: '${emp['id'] ?? ''}',
      employeeName: '${emp['name'] ?? (first.isEmpty ? '' : first)}',
      date: dateKeyOf(j['date'] ?? date),
      status: rec['status'] as String?,
      checkInAt: rec['checkInAt'] as String?,
      checkOutAt: rec['checkOutAt'] as String?,
      isLate: rec['isLate'] == true,
      lateMinutes: _int(rec['lateMinutes']),
      statusOverride: rec['statusOverride'] == true ||
          rec['status_override'] == true ||
          rec['override'] == true,
      missingCheckout: rec['missingCheckout'] == true,
      note: (rec['note'] ?? rec['remarks']) as String?,
      checkInMapsUrl: mapsFor('IN', 'checkInMapsUrl'),
      checkOutMapsUrl: mapsFor('OUT', 'checkOutMapsUrl'),
      punches: punches,
      auditLogs: [for (final a in _maps(j['auditLogs'])) AuditEntry.fromJson(a)],
    );
  }
}

/// Body of PUT attendance/{employeeId}/{date} (contract C).
class AttendanceEdit {
  const AttendanceEdit({
    this.status,
    this.checkInAt,
    this.checkOutAt,
    this.isLate,
    this.lateMinutes,
    required this.note,
  });
  final String? status;
  final String? checkInAt;
  final String? checkOutAt;
  final bool? isLate;
  final int? lateMinutes;
  final String note;

  Map<String, dynamic> toJson() => {
        'status': ?status,
        'checkInAt': ?checkInAt,
        'checkOutAt': ?checkOutAt,
        'isLate': ?isLate,
        'lateMinutes': ?lateMinutes,
        'note': note,
      };
}

/// Today's list row for SA/HR dashboards (contract B).
class TodayEmployee {
  const TodayEmployee({
    required this.employeeId,
    this.code = '',
    this.name = '',
    this.status = 'NONE',
    this.statusLabel = '',
    this.inTime,
    this.outTime,
    this.isLate = false,
    this.lateMinutes = 0,
    this.missingCheckout = false,
    this.earning,
    this.checkInMapsUrl,
    this.checkOutMapsUrl,
  });
  final String employeeId;
  final String code;
  final String name;
  final String status;
  final String statusLabel;
  final String? inTime;
  final String? outTime;
  final bool isLate;
  final int lateMinutes;
  final bool missingCheckout;
  final num? earning;
  final String? checkInMapsUrl;
  final String? checkOutMapsUrl;

  factory TodayEmployee.fromJson(Map<String, dynamic> j) => TodayEmployee(
        employeeId: '${j['employeeId'] ?? ''}',
        code: '${j['employeeCode'] ?? ''}',
        name: '${j['name'] ?? ''}',
        status: '${j['status'] ?? 'NONE'}',
        statusLabel: '${j['statusLabel'] ?? ''}',
        inTime: j['inTime']?.toString(),
        outTime: j['outTime']?.toString(),
        isLate: j['isLate'] == true,
        lateMinutes: _int(j['lateMinutes']),
        missingCheckout: j['missingCheckout'] == true,
        earning: numOrNull(j['earning']),
        checkInMapsUrl: j['checkInMapsUrl'] as String?,
        checkOutMapsUrl: j['checkOutMapsUrl'] as String?,
      );
}

class TodayDashboard {
  const TodayDashboard({
    required this.date,
    this.counts = const {},
    this.todaysEarnings,
    this.employees = const [],
  });
  final String date;
  final Map<String, num> counts;
  final num? todaysEarnings;
  final List<TodayEmployee> employees;

  num count(String k) => counts[k] ?? 0;

  factory TodayDashboard.fromJson(Map<String, dynamic> j) => TodayDashboard(
        date: dateKeyOf(j['date']),
        counts: {
          for (final k in const [
            'totalEmployees', 'present', 'absent', 'halfDay', 'late', 'onLeave',
            'weeklyOff', 'holiday', 'missingCheckouts', 'notCheckedInYet'
          ])
            if (numOrNull(j[k]) != null) k: numOrNull(j[k])!
        },
        todaysEarnings: numOrNull(j['todaysEarnings']),
        employees: [for (final e in _maps(j['employees'])) TodayEmployee.fromJson(e)],
      );
}
