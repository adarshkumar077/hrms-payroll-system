import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../auth/data/auth_controller.dart';
import '../../payroll/data/payroll_models.dart';

class LeaveBalanceItem {
  const LeaveBalanceItem(this.name, this.available, {this.code = ''});
  final String name;
  final num available;

  /// Leave type code, e.g. `PL` (paid leave).
  final String code;
}

class MeHome {
  const MeHome({
    required this.unreadNotifications,
    required this.announcements,
  });
  final int unreadNotifications;
  final List<String> announcements;
}

/// Summary numbers for the dashboard, built only from endpoints in
/// docs/api-contract-core.md (the /dashboard/* aggregation routes are out of
/// the core contract, so they are not used).
class DashboardRepository {
  DashboardRepository(this.api);
  final ApiClient api;

  /// E1 with pageSize 1: only `total` is needed.
  Future<int> headcount() async {
    final r = await api.get<Map<String, dynamic>>('/employees',
        query: {'pageSize': 1, 'isActive': 'true'});
    return (r['total'] as num?)?.toInt() ?? 0;
  }

  /// R5: headcount per department.
  Future<List<Map<String, dynamic>>> departments() async => asMapList(
      (await api.get<Map<String, dynamic>>('/reports/department'))['rows']);

  /// P9 (SUPER_ADMIN only): newest run.
  Future<PayrollRun?> latestRun() async {
    final runs = asMapList(await api.get<List<dynamic>>('/payroll/runs'));
    return runs.isEmpty ? null : PayrollRun.fromJson(runs.first);
  }

  /// E-5: newest approved/locked payslip.
  Future<PayrollLine?> latestPayslip() async {
    final r = asMapList(await api.get<List<dynamic>>('/me/payslips'));
    return r.isEmpty ? null : PayrollLine.fromJson(r.first);
  }

  /// L3.
  Future<List<LeaveBalanceItem>> leaveBalances() async {
    final r = asMapList(await api.get<List<dynamic>>('/me/leave/balances'));
    return r.map((b) {
      final lt = asMap(b['leaveType']);
      final name = (lt['name'] ?? lt['code'] ?? b['name'] ?? 'Leave') as String;
      final avail = b['available'] ?? b['balance'] ?? 0;
      return LeaveBalanceItem(name, avail is num ? avail : num.tryParse('$avail') ?? 0,
          code: '${lt['code'] ?? ''}');
    }).toList();
  }

  /// E-9.
  Future<num> depositBalance() async {
    final r = await api.get<Map<String, dynamic>>('/me/deposits');
    final b = r['balance'];
    return b is num ? b : num.tryParse('$b') ?? 0;
  }

  /// E-1.
  Future<MeHome> meHome() async {
    final r = await api.get<Map<String, dynamic>>('/me');
    return MeHome(
      unreadNotifications: (r['unreadNotifications'] as num?)?.toInt() ?? 0,
      announcements: asMapList(r['announcements'])
          .map((a) => (a['title'] ?? '') as String)
          .where((t) => t.isNotEmpty)
          .toList(),
    );
  }
}

final dashboardRepoProvider =
    Provider((ref) => DashboardRepository(ref.watch(apiClientProvider)));

final headcountProvider = FutureProvider.autoDispose<int>(
    (ref) => ref.watch(dashboardRepoProvider).headcount());
final departmentsProvider =
    FutureProvider.autoDispose<List<Map<String, dynamic>>>(
        (ref) => ref.watch(dashboardRepoProvider).departments());
final latestRunProvider = FutureProvider.autoDispose<PayrollRun?>(
    (ref) => ref.watch(dashboardRepoProvider).latestRun());
final latestPayslipProvider = FutureProvider.autoDispose<PayrollLine?>(
    (ref) => ref.watch(dashboardRepoProvider).latestPayslip());
final leaveBalancesProvider =
    FutureProvider.autoDispose<List<LeaveBalanceItem>>(
        (ref) => ref.watch(dashboardRepoProvider).leaveBalances());
final depositProvider = FutureProvider.autoDispose<num>(
    (ref) => ref.watch(dashboardRepoProvider).depositBalance());
final meHomeProvider = FutureProvider.autoDispose<MeHome>(
    (ref) => ref.watch(dashboardRepoProvider).meHome());
