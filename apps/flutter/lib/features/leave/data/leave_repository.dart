import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../auth/data/auth_controller.dart';
import '../../attendance/data/ledger_models.dart';
import 'leave_models.dart';

List<T> _list<T>(Object? raw, T Function(Map<String, dynamic>) f) =>
    [for (final e in (raw as List? ?? const [])) f((e as Map).cast<String, dynamic>())];

class LeaveRepository {
  LeaveRepository(this._api);
  final ApiClient _api;

  Future<List<LeaveType>> types() async =>
      _list(await _api.get<List<dynamic>>('/leave/types'), LeaveType.fromJson);

  /// L2 (HR / Super Admin): idempotent default seed.
  Future<List<LeaveType>> seedTypes() async => _list(
      await _api.post<List<dynamic>>('/leave/types/seed'), LeaveType.fromJson);

  /// L3. Accepts a bare list or `{balances: [...], ulob: {...}}`.
  Future<({List<LeaveBalance> balances, UlobInfo? ulob})> myBalancesResult(
      {int? year}) async {
    final r = await _api
        .get<Object?>('/me/leave/balances', query: {'year': ?year});
    if (r is Map) {
      return (
        balances: _list(r['balances'] ?? r['items'], LeaveBalance.fromJson),
        ulob: UlobInfo.parse(r['ulob'])
      );
    }
    return (balances: _list(r, LeaveBalance.fromJson), ulob: null);
  }

  Future<List<LeaveBalance>> myBalances({int? year}) async =>
      (await myBalancesResult(year: year)).balances;

  Future<LeaveApplication> apply(ApplyRequest r) async =>
      LeaveApplication.fromJson(await _api.post<Map<String, dynamic>>(
          '/me/leave/apply',
          body: r.toJson()));

  Future<List<LeaveApplication>> myApplications() async => _list(
      await _api.get<List<dynamic>>('/me/leave/applications'),
      LeaveApplication.fromJson);

  /// L7: cancel (withdraw) a pending application.
  Future<void> withdraw(String id) =>
      _api.put<Object?>('/me/leave/applications/$id/withdraw');

  Future<List<LeaveApplication>> approvals() async => _list(
      await _api.get<List<dynamic>>('/leave/approvals'),
      LeaveApplication.fromJson);

  Future<void> review(String id, {required bool approve, String? comment}) =>
      _api.post<Object?>('/leave/approvals/$id/review', body: {
        'status': approve ? 'APPROVED' : 'REJECTED',
        if (comment != null && comment.isNotEmpty) 'comment': comment,
      });

  /// L11 (HR / Super Admin).
  Future<List<SheetRow>> balanceSheet({int? year}) async {
    final r = await _api.get<Map<String, dynamic>>('/leave/balance-sheet',
        query: {'year': ?year});
    return _list(r['sheet'], SheetRow.fromJson);
  }

  Future<List<LedgerEntry>> ledger(String employeeId) async => _list(
      await _api.get<List<dynamic>>('/employees/$employeeId/leave/ledger'),
      LedgerEntry.fromJson);
}

final leaveRepoProvider =
    Provider((ref) => LeaveRepository(ref.watch(apiClientProvider)));

final leaveTypesProvider = FutureProvider.autoDispose<List<LeaveType>>(
    (ref) => ref.watch(leaveRepoProvider).types());

final myBalancesResultProvider = FutureProvider.autoDispose<
        ({List<LeaveBalance> balances, UlobInfo? ulob})>(
    (ref) => ref.watch(leaveRepoProvider).myBalancesResult());

final myBalancesProvider = FutureProvider.autoDispose<List<LeaveBalance>>(
    (ref) async => (await ref.watch(myBalancesResultProvider.future)).balances);

final myApplicationsProvider =
    FutureProvider.autoDispose<List<LeaveApplication>>(
        (ref) => ref.watch(leaveRepoProvider).myApplications());

final leaveApprovalsProvider =
    FutureProvider.autoDispose<List<LeaveApplication>>(
        (ref) => ref.watch(leaveRepoProvider).approvals());

final balanceSheetProvider = FutureProvider.autoDispose<List<SheetRow>>(
    (ref) => ref.watch(leaveRepoProvider).balanceSheet());

final ledgerProvider = FutureProvider.autoDispose.family<List<LedgerEntry>, String>(
    (ref, id) => ref.watch(leaveRepoProvider).ledger(id));
