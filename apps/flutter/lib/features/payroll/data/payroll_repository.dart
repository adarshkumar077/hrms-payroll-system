import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../auth/data/auth_controller.dart';
import 'payroll_models.dart';

/// Payroll runs, exports, statutory rules, tax openings and payslips
/// (docs/api-contract-core.md section 10).
class PayrollRepository {
  PayrollRepository(this.api);
  final ApiClient api;

  Future<List<PayrollRun>> runs() async {
    final r = await api.get<List<dynamic>>('/payroll/runs');
    return asMapList(r).map(PayrollRun.fromJson).toList();
  }

  Future<PayrollRun> run(String id) async => PayrollRun.fromJson(
      await api.get<Map<String, dynamic>>('/payroll/runs/$id'));

  Future<PayrollRun> generate(int year, int month) async =>
      PayrollRun.fromJson(await api.post<Map<String, dynamic>>(
          '/payroll/generate',
          body: {'year': year, 'month': month}));

  Future<PayrollRun> approve(String runId) async =>
      PayrollRun.fromJson(await api
          .post<Map<String, dynamic>>('/payroll/runs/$runId/approve', body: {}));

  Future<void> markPaid(String lineId) async {
    await api.post<dynamic>('/payroll/lines/$lineId/paid', body: {});
  }

  Future<ExportValidation> exportValidation(String runId) async =>
      ExportValidation.fromJson(await api.get<Map<String, dynamic>>(
          '/payroll/runs/$runId/exports/validation'));

  /// [kind]: `pf-ecr`, `esi`, `bank`.
  Future<DownloadedFile> exportRun(String runId, String kind,
          {String? fallbackName}) =>
      api.download('/payroll/runs/$runId/exports/$kind',
          fallbackName: fallbackName ?? kind);

  Future<DownloadedFile> exportTds(String fy, {String format = 'excel'}) =>
      api.download('/payroll/exports/tds',
          query: {'fy': fy, 'format': format}, fallbackName: 'tds-$fy.xlsx');

  Future<StatutoryRules> statutoryRules([String? fy]) async =>
      StatutoryRules.fromJson(await api.get<Map<String, dynamic>>(
          '/payroll/statutory-rules',
          query: {if (fy != null && fy.isNotEmpty) 'financialYear': fy}));

  Future<List<TaxOpeningRow>> taxOpening(String fy) async {
    final r = await api.get<Map<String, dynamic>>(
        '/payroll/tax-opening-balances',
        query: {'financialYear': fy});
    return asMapList(r['rows']).map(TaxOpeningRow.fromJson).toList();
  }

  Future<TaxOpeningResult> saveTaxOpening({
    required String fy,
    required String source,
    required List<Map<String, dynamic>> rows,
    required bool dryRun,
  }) async =>
      TaxOpeningResult.fromJson(await api.put<Map<String, dynamic>>(
          '/payroll/tax-opening-balances',
          body: {
            'financialYear': fy,
            'source': source,
            'rows': rows,
            'dryRun': dryRun,
          }));

  Future<void> deleteTaxOpening(String id) async {
    await api.delete<dynamic>('/payroll/tax-opening-balances/$id');
  }

  // ---- Employee self-service ----

  Future<List<PayrollLine>> myPayslips() async {
    final r = await api.get<List<dynamic>>('/me/payslips');
    return asMapList(r).map((e) => PayrollLine.fromJson(e)).toList();
  }

  Future<PayrollLine> myPayslip(String id) async => PayrollLine.fromJson(
      await api.get<Map<String, dynamic>>('/payroll/my-payslips/$id'));

  Future<List<PayrollHistoryEntry>> payrollHistory(String employeeId) async {
    final r = await api
        .get<List<dynamic>>('/employees/$employeeId/payroll-history');
    return asMapList(r).map(PayrollHistoryEntry.fromJson).toList();
  }
}

final payrollRepoProvider =
    Provider((ref) => PayrollRepository(ref.watch(apiClientProvider)));

final payrollRunsProvider = FutureProvider.autoDispose<List<PayrollRun>>(
    (ref) => ref.watch(payrollRepoProvider).runs());

final payrollRunProvider = FutureProvider.autoDispose.family<PayrollRun, String>(
    (ref, id) => ref.watch(payrollRepoProvider).run(id));

final statutoryRulesProvider = FutureProvider.autoDispose
    .family<StatutoryRules, String>(
        (ref, fy) => ref.watch(payrollRepoProvider).statutoryRules(fy));

final taxOpeningProvider = FutureProvider.autoDispose
    .family<List<TaxOpeningRow>, String>(
        (ref, fy) => ref.watch(payrollRepoProvider).taxOpening(fy));

final myPayslipsProvider = FutureProvider.autoDispose<List<PayrollLine>>(
    (ref) => ref.watch(payrollRepoProvider).myPayslips());

final myPayslipProvider = FutureProvider.autoDispose
    .family<PayrollLine, String>(
        (ref, id) => ref.watch(payrollRepoProvider).myPayslip(id));

final myPayrollHistoryProvider =
    FutureProvider.autoDispose<List<PayrollHistoryEntry>>((ref) async {
  final id = ref.watch(authControllerProvider).user?.employeeId;
  if (id == null) return const [];
  return ref.watch(payrollRepoProvider).payrollHistory(id);
});
