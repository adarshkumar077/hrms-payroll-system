import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/util/dates.dart';

/// AttendanceDayStatus (contract section 15). `L` = Late (present and paid),
/// `PL` = Paid Leave. `NONE` = no entry.
class AttStatus {
  const AttStatus._();
  static const none = 'NONE';
  static const all = ['P', 'L', 'A', 'HD', 'PL', 'ULOB', 'WO', 'H', 'PH', 'WFH', 'OD'];

  static const labels = {
    'P': 'Present',
    'L': 'Late',
    'A': 'Absent',
    'HD': 'Half day',
    'PL': 'Paid leave',
    'ULOB': 'Unpaid leave (ULOB)',
    'WO': 'Weekly off',
    'H': 'Holiday',
    'PH': 'Paid holiday',
    'WFH': 'Work from home',
    'OD': 'On duty',
    'NONE': 'No entry',
  };

  static const colors = {
    'P': Color(0xFF10B981),
    'L': Color(0xFFF59E0B),
    'A': Color(0xFFEF4444),
    'HD': Color(0xFFF97316),
    'PL': Color(0xFF3B82F6),
    'ULOB': Color(0xFF9F1239),
    'WO': Color(0xFF94A3B8),
    'H': Color(0xFF8B5CF6),
    'PH': Color(0xFF7C3AED),
    'WFH': Color(0xFF06B6D4),
    'OD': Color(0xFF4F46E5),
  };

  static String label(String s) => labels[s] ?? s;
  static Color color(String s) => colors[s] ?? Brand.ink200;
}

class CalendarDay {
  const CalendarDay({
    required this.date,
    required this.status,
    this.dayOfWeek = 0,
    this.isToday = false,
    this.isWeekOff = false,
    this.isHoliday = false,
    this.holidayName,
    this.checkInAt,
    this.checkOutAt,
    this.workMinutes,
    this.remarks,
  });

  final String date; // YYYY-MM-DD
  final String status;
  final int dayOfWeek; // 0 = Sunday
  final bool isToday;
  final bool isWeekOff;
  final bool isHoliday;
  final String? holidayName;
  final String? checkInAt;
  final String? checkOutAt;
  final num? workMinutes;
  final String? remarks;

  int get day => int.parse(date.substring(8, 10));

  factory CalendarDay.fromJson(Map<String, dynamic> j) => CalendarDay(
        date: dateKeyOf(j['date']),
        status: (j['status'] ?? 'NONE') as String,
        dayOfWeek: (j['dayOfWeek'] as num?)?.toInt() ?? 0,
        isToday: j['isToday'] == true,
        isWeekOff: j['isWeekOff'] == true,
        isHoliday: j['isHoliday'] == true,
        holidayName: j['holidayName'] as String?,
        checkInAt: j['checkInAt'] as String?,
        checkOutAt: j['checkOutAt'] as String?,
        workMinutes: j['workMinutes'] as num?,
        remarks: j['remarks'] as String?,
      );
}

class IncentiveInfo {
  const IncentiveInfo({
    required this.enabled,
    required this.eligible,
    this.amount = 0,
    this.maxLateMarks = 0,
    this.currentLateMarks = 0,
  });

  final bool enabled;
  final bool eligible;
  final num amount;
  final int maxLateMarks;
  final int currentLateMarks;

  static IncentiveInfo? fromJson(Object? v) {
    if (v is! Map) return null;
    return IncentiveInfo(
      enabled: v['enabled'] == true,
      eligible: v['eligible'] == true,
      amount: (v['amount'] as num?) ?? 0,
      maxLateMarks: (v['maxLateMarks'] as num?)?.toInt() ?? 0,
      currentLateMarks: (v['currentLateMarks'] as num?)?.toInt() ?? 0,
    );
  }
}

class MyCalendar {
  const MyCalendar({
    required this.year,
    required this.month,
    required this.days,
    required this.summary,
    this.incentive,
  });

  final int year;
  final int month;
  final List<CalendarDay> days;
  final Map<String, num> summary;
  final IncentiveInfo? incentive;

  CalendarDay? get today {
    for (final d in days) {
      if (d.isToday) return d;
    }
    return null;
  }

  MyCalendar withIncentive(IncentiveInfo? i) => MyCalendar(
      year: year, month: month, days: days, summary: summary, incentive: i);

  factory MyCalendar.fromJson(Map<String, dynamic> j) => MyCalendar(
        year: (j['year'] as num).toInt(),
        month: (j['month'] as num).toInt(),
        days: [
          for (final d in (j['days'] as List? ?? const []))
            CalendarDay.fromJson((d as Map).cast<String, dynamic>())
        ],
        summary: {
          for (final e in ((j['summary'] as Map?) ?? const {}).entries)
            e.key as String: (e.value as num?) ?? 0
        },
      );
}

class EmployeeRef {
  const EmployeeRef({
    required this.id,
    required this.employeeCode,
    required this.name,
    this.department,
  });

  final String id;
  final String employeeCode;
  final String name;
  final String? department;

  factory EmployeeRef.fromJson(Map<String, dynamic> j) => EmployeeRef(
        id: j['id'] as String,
        employeeCode: (j['employeeCode'] ?? '') as String,
        name: [j['firstName'], j['lastName']]
            .where((e) => e != null && e.toString().isNotEmpty)
            .join(' '),
        department: j['department'] as String?,
      );
}

class DayRecord {
  const DayRecord({
    required this.status,
    this.checkInAt,
    this.checkOutAt,
    this.workMinutes,
    this.isLate = false,
    this.missingCheckout = false,
    this.statusOverride = false,
    this.checkInMapsUrl,
    this.checkOutMapsUrl,
  });

  final String status;
  final String? checkInAt;
  final String? checkOutAt;
  final num? workMinutes;
  final bool isLate;
  final bool missingCheckout;
  final bool statusOverride;

  /// Only present for SA/HR/ADMIN.
  final String? checkInMapsUrl;
  final String? checkOutMapsUrl;

  static DayRecord? fromJson(Object? v) {
    if (v is! Map) return null;
    return DayRecord(
      status: (v['status'] ?? 'NONE') as String,
      checkInAt: v['checkInAt'] as String?,
      checkOutAt: v['checkOutAt'] as String?,
      workMinutes: v['workMinutes'] as num?,
      isLate: v['isLate'] == true,
      missingCheckout: v['missingCheckout'] == true,
      statusOverride: v['statusOverride'] == true || v['override'] == true,
      checkInMapsUrl: v['checkInMapsUrl'] as String?,
      checkOutMapsUrl: v['checkOutMapsUrl'] as String?,
    );
  }
}

/// One row of the HR console / team view (AT4, AT15).
class EmployeeDay {
  const EmployeeDay({required this.employee, this.record});
  final EmployeeRef employee;
  final DayRecord? record;

  String get status => record?.status ?? AttStatus.none;

  factory EmployeeDay.fromJson(Map<String, dynamic> j) => EmployeeDay(
        employee:
            EmployeeRef.fromJson((j['employee'] as Map).cast<String, dynamic>()),
        record: DayRecord.fromJson(j['record']),
      );
}

/// Monthly grid source (AT5).
class MonthlyGrid {
  const MonthlyGrid({
    required this.year,
    required this.month,
    required this.employees,
    required this.cells,
  });

  final int year;
  final int month;
  final List<EmployeeRef> employees;

  /// `employeeId|YYYY-MM-DD` -> status
  final Map<String, String> cells;

  int get daysInMonth => DateTime(year, month + 1, 0).day;

  static String key(String employeeId, String date) => '$employeeId|$date';

  String statusAt(String employeeId, String date) =>
      cells[key(employeeId, date)] ?? AttStatus.none;

  MonthlyGrid withCell(String employeeId, String date, String status) =>
      MonthlyGrid(
        year: year,
        month: month,
        employees: employees,
        cells: {...cells, key(employeeId, date): status},
      );

  factory MonthlyGrid.fromJson(Map<String, dynamic> j) => MonthlyGrid(
        year: (j['year'] as num).toInt(),
        month: (j['month'] as num).toInt(),
        employees: [
          for (final e in (j['employees'] as List? ?? const []))
            EmployeeRef.fromJson((e as Map).cast<String, dynamic>())
        ],
        cells: {
          for (final r in (j['records'] as List? ?? const []))
            MonthlyGrid.key((r as Map)['employeeId'] as String,
                dateKeyOf(r['date'])): (r['status'] ?? 'NONE') as String
        },
      );
}

/// What the phone/browser captured for a punch.
class PunchRequest {
  const PunchRequest({
    required this.punchType,
    required this.selfieDataUrl,
    required this.latitude,
    required this.longitude,
    required this.address,
    this.accuracyM,
    this.deviceInfo,
  });

  final String punchType; // IN | OUT
  final String selfieDataUrl;
  final double latitude;
  final double longitude;
  final double? accuracyM;
  final String address;
  final String? deviceInfo;

  Map<String, dynamic> toJson() => {
        'method': 'SELFIE',
        'punchType': punchType,
        'selfieUrl': selfieDataUrl,
        'latitude': latitude,
        'longitude': longitude,
        'accuracyM': ?accuracyM,
        'address': address,
        'mapsUrl': 'https://www.google.com/maps?q=$latitude,$longitude',
        'deviceInfo': ?deviceInfo,
      };
}
