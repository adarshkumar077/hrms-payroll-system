import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../auth/data/auth_controller.dart';
import '../../../core/util/dates.dart';
import 'attendance_models.dart';
import 'ledger_models.dart';

class AttendanceRepository {
  AttendanceRepository(this._api);
  final ApiClient _api;

  /// AT3 calendar + AT2 summary (for the incentive block).
  Future<MyCalendar> myCalendar(int year, int month) async {
    final q = {'year': year, 'month': month};
    final cal = await _api.get<Map<String, dynamic>>('/me/attendance/calendar',
        query: q);
    IncentiveInfo? incentive;
    try {
      final s = await _api.get<Map<String, dynamic>>('/me/attendance/summary',
          query: q);
      incentive = IncentiveInfo.fromJson(s['incentive']);
    } catch (_) {
      // Incentive info is optional; the calendar still renders.
    }
    return MyCalendar.fromJson(cal).withIncentive(incentive);
  }

  /// AT1. Throws ApiError with the server's message on rejection.
  Future<void> punch(PunchRequest req) =>
      _api.post<Object?>('/me/attendance/mark', body: req.toJson());

  /// AT4: HR day view.
  Future<List<EmployeeDay>> console(String date) async {
    final r = await _api
        .get<List<dynamic>>('/attendance/console', query: {'date': date});
    return [
      for (final e in r) EmployeeDay.fromJson((e as Map).cast<String, dynamic>())
    ];
  }

  /// AT15: team view.
  Future<List<EmployeeDay>> team(String date) async {
    final r =
        await _api.get<List<dynamic>>('/attendance/team', query: {'date': date});
    return [
      for (final e in r) EmployeeDay.fromJson((e as Map).cast<String, dynamic>())
    ];
  }

  /// AT5: monthly grid.
  Future<MonthlyGrid> monthly(int year, int month) async => MonthlyGrid.fromJson(
      await _api.get<Map<String, dynamic>>('/attendance/monthly',
          query: {'year': year, 'month': month}));

  /// AT12: set the status of one employee-day.
  Future<void> setStatus(String employeeId, String date, String status,
          {String? note}) =>
      _api.put<Object?>('/attendance/$employeeId/$date', body: {
        'status': status,
        if (note != null && note.isNotEmpty) 'note': note,
      });

  /// Contract C: full edit (status, times, late, note). A 409 (payroll
  /// locked) or 400 surfaces as an ApiError carrying the server message.
  Future<void> editRecord(String employeeId, String date, AttendanceEdit e) =>
      _api.put<Object?>('/attendance/$employeeId/$date', body: e.toJson());

  /// Contract C: record + punches + audit history for one day.
  Future<RecordDetail> recordDetail(String employeeId, String date) async =>
      RecordDetail.fromJson(
          await _api.get<Map<String, dynamic>>(
              '/attendance/records/$employeeId/$date'),
          date: date);

  /// Contract A. Employees always get their own ledger (no [employeeId]).
  Future<EmployeeLedger> ledger(int year, int month, {String? employeeId}) async {
    final r = await _api.get<Map<String, dynamic>>('/attendance/ledger', query: {
      'year': year,
      'month': month,
      'employeeId': ?employeeId,
    });
    // HR without employeeId returns a list; take the first so callers always
    // get one ledger.
    if (r['employee'] == null && r['employees'] is List) {
      final l = r['employees'] as List;
      if (l.isEmpty) throw StateError('No ledger');
      return EmployeeLedger.fromJson((l.first as Map).cast<String, dynamic>());
    }
    return EmployeeLedger.fromJson(r);
  }

  /// Contract B (SA/HR/ADMIN).
  Future<TodayDashboard> today({String? date}) async => TodayDashboard.fromJson(
      await _api.get<Map<String, dynamic>>('/attendance/dashboard/today',
          query: {'date': ?date}));

  /// Active employees for pickers.
  Future<List<EmployeeRef>> employeeOptions() async {
    final r = await _api.get<Map<String, dynamic>>('/employees',
        query: {'pageSize': 200, 'isActive': 'true'});
    return [
      for (final e in (r['items'] as List? ?? const []))
        EmployeeRef.fromJson((e as Map).cast<String, dynamic>())
    ];
  }

  /// Bulk mark: one AT12 per employee, reporting partial failures.
  Future<BulkResult> bulkSetStatus(
      Iterable<String> employeeIds, String date, String status,
      {String? note}) async {
    var ok = 0;
    final failed = <String, String>{};
    for (final id in employeeIds) {
      try {
        await setStatus(id, date, status, note: note);
        ok++;
      } catch (e) {
        failed[id] = e.toString();
      }
    }
    return BulkResult(ok, failed);
  }
}

class BulkResult {
  const BulkResult(this.succeeded, this.failed);
  final int succeeded;
  final Map<String, String> failed;
}

final attendanceRepoProvider =
    Provider((ref) => AttendanceRepository(ref.watch(apiClientProvider)));

typedef YearMonth = ({int year, int month});

final myCalendarProvider = FutureProvider.autoDispose
    .family<MyCalendar, YearMonth>((ref, ym) =>
        ref.watch(attendanceRepoProvider).myCalendar(ym.year, ym.month));

final monthlyGridProvider = FutureProvider.autoDispose
    .family<MonthlyGrid, YearMonth>((ref, ym) =>
        ref.watch(attendanceRepoProvider).monthly(ym.year, ym.month));

final consoleProvider = FutureProvider.autoDispose
    .family<List<EmployeeDay>, String>(
        (ref, date) => ref.watch(attendanceRepoProvider).console(date));

final teamProvider = FutureProvider.autoDispose
    .family<List<EmployeeDay>, String>(
        (ref, date) => ref.watch(attendanceRepoProvider).team(date));

typedef LedgerQuery = ({int year, int month, String? employeeId});

final monthLedgerProvider = FutureProvider.autoDispose
    .family<EmployeeLedger, LedgerQuery>((ref, q) => ref
        .watch(attendanceRepoProvider)
        .ledger(q.year, q.month, employeeId: q.employeeId));

final recordDetailProvider = FutureProvider.autoDispose
    .family<RecordDetail, ({String employeeId, String date})>((ref, q) =>
        ref.watch(attendanceRepoProvider).recordDetail(q.employeeId, q.date));

final todayDashboardProvider = FutureProvider.autoDispose<TodayDashboard>(
    (ref) => ref.watch(attendanceRepoProvider).today(date: dateKey(DateTime.now())));

final employeeOptionsProvider = FutureProvider.autoDispose<List<EmployeeRef>>(
    (ref) => ref.watch(attendanceRepoProvider).employeeOptions());
