import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/api/session.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/util/download_action.dart';
import '../../../core/api/api_client.dart';
import '../../../core/util/format.dart';
import '../../../core/widgets/page_parts.dart';
import '../../auth/data/auth_controller.dart';
import '../data/payroll_models.dart';
import '../data/payroll_repository.dart';
import 'payslip_pdf.dart';
import 'payslip_view.dart';
import 'run_lines_table.dart';

Future<bool> _confirm(BuildContext context, String title, String body,
        String action) async =>
    await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(title),
        content: Text(body),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(ctx, false),
              child: const Text('Cancel')),
          FilledButton(
              onPressed: () => Navigator.pop(ctx, true), child: Text(action)),
        ],
      ),
    ) ??
    false;

Future<void> _markPaid(
    BuildContext context, WidgetRef ref, String runId, PayrollLine l) async {
  final ok = await _confirm(
      context,
      'Mark as paid',
      'Mark ${l.employee?.name ?? 'this line'} (${inr(l.net)}) as paid?',
      'Mark paid');
  if (!ok || !context.mounted) return;
  try {
    await ref.read(payrollRepoProvider).markPaid(l.id);
    ref.invalidate(payrollRunProvider(runId));
    if (context.mounted) showSnack(context, 'Marked as paid');
  } catch (e) {
    if (context.mounted) showSnack(context, errorMessage(e), error: true);
  }
}

/// Run detail: status, totals, approve, exports and the lines table.
class PayrollRunPage extends ConsumerStatefulWidget {
  const PayrollRunPage({super.key, required this.runId});
  final String runId;

  @override
  ConsumerState<PayrollRunPage> createState() => _PayrollRunPageState();
}

class _PayrollRunPageState extends ConsumerState<PayrollRunPage> {
  bool _approving = false;
  String? _downloading;
  ExportValidation? _validation;
  bool _validationRequested = false;

  Future<void> _approve(PayrollRun run) async {
    final ok = await _confirm(
        context,
        'Approve and lock ${run.periodLabel}?',
        'Loan EMIs, reimbursements and ESD will post. A locked run cannot be '
            'regenerated.',
        'Approve & lock');
    if (!ok || !mounted) return;
    setState(() => _approving = true);
    try {
      await ref.read(payrollRepoProvider).approve(run.id);
      ref.invalidate(payrollRunProvider(run.id));
      ref.invalidate(payrollRunsProvider);
      if (mounted) showSnack(context, 'Approved and locked');
    } catch (e) {
      if (mounted) showSnack(context, errorMessage(e), error: true);
    } finally {
      if (mounted) setState(() => _approving = false);
    }
  }

  Future<void> _export(String key, Future<DownloadedFile> Function() fetch) async {
    setState(() => _downloading = key);
    await runDownload(context, fetch,
        note: (f) => (int.tryParse(f.headers['x-missing-uan'] ?? '') ?? 0) > 0
            ? '${f.headers['x-missing-uan']} member(s) without a UAN were left out.'
            : '');
    if (mounted) setState(() => _downloading = null);
  }

  void _loadValidation(PayrollRun run) {
    if (_validationRequested) return;
    _validationRequested = true;
    ref.read(payrollRepoProvider).exportValidation(run.id).then((v) {
      if (mounted) setState(() => _validation = v);
    }).catchError((_) {});
  }

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(authControllerProvider).user;
    final isSuper = user?.hasAnyRole(const [Roles.superAdmin]) ?? false;
    final canExport =
        user?.hasAnyRole(const [Roles.superAdmin, Roles.hr]) ?? false;
    final async = ref.watch(payrollRunProvider(widget.runId));

    return async.when(
      loading: () => const Center(child: CircularProgressIndicator()),
      error: (e, _) => ErrorView(
          error: e,
          onRetry: () => ref.invalidate(payrollRunProvider(widget.runId))),
      data: (run) {
        if (canExport && run.isFinal) {
          WidgetsBinding.instance.addPostFrameCallback((_) {
            if (mounted) _loadValidation(run);
          });
        }
        final repo = ref.read(payrollRepoProvider);
        final theme = Theme.of(context);
        final fy = financialYearOf(run.year, run.month);
        return PageBody(children: [
          Row(children: [
            IconButton(
                tooltip: 'Back to payroll',
                onPressed: () => context.go('/payroll'),
                icon: const Icon(Icons.arrow_back)),
            Expanded(
                child: Text('Payroll ${run.periodLabel}',
                    style: theme.textTheme.headlineSmall)),
            StatusChip(run.status),
          ]),
          const SizedBox(height: 12),
          Wrap(spacing: 12, runSpacing: 12, children: [
            _Stat('Employees', '${run.lines.length}'),
            _Stat('Gross', inr(run.totalGross)),
            _Stat('Deductions', inr(run.totalDeductions)),
            _Stat('Net payable', inr(run.totalNet), highlight: true),
          ]),
          const SizedBox(height: 16),
          if (isSuper && !run.isFinal)
            Padding(
              padding: const EdgeInsets.only(bottom: 16),
              child: Align(
                alignment: Alignment.centerLeft,
                child: FilledButton.icon(
                  onPressed: _approving ? null : () => _approve(run),
                  icon: const Icon(Icons.lock_outline),
                  label: Text(_approving ? 'Approving…' : 'Approve & lock'),
                ),
              ),
            ),
          if (canExport && run.isFinal)
            SectionCard(
              title: 'Exports',
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Wrap(spacing: 8, runSpacing: 8, children: [
                  for (final x in const [
                    ('pf-ecr', 'PF ECR (.txt)', Icons.description_outlined),
                    ('esi', 'ESI sheet (.xlsx)', Icons.table_chart_outlined),
                    ('bank', 'Bank file (.csv)', Icons.account_balance_outlined),
                  ])
                    OutlinedButton.icon(
                      onPressed: _downloading != null
                          ? null
                          : () => _export(
                              x.$1,
                              () => repo.exportRun(run.id, x.$1,
                                  fallbackName:
                                      '${x.$1}-${periodKey(run.year, run.month)}')),
                      icon: Icon(x.$3),
                      label: Text(_downloading == x.$1 ? 'Preparing…' : x.$2),
                    ),
                  OutlinedButton.icon(
                    onPressed: _downloading != null
                        ? null
                        : () => _export('tds', () => repo.exportTds(fy)),
                    icon: const Icon(Icons.receipt_long_outlined),
                    label: Text(_downloading == 'tds'
                        ? 'Preparing…'
                        : 'TDS / Form 16 data FY $fy (.xlsx)'),
                  ),
                ]),
                const SizedBox(height: 8),
                Text(
                  'The TDS export is data for Form 16 / 24Q preparation, not the '
                  'official form. Verify statutory files with your CA before filing.',
                  style: theme.textTheme.bodySmall?.copyWith(color: Brand.ink500),
                ),
                if (_validation != null && !_validation!.isClean) ...[
                  const SizedBox(height: 12),
                  _ValidationWarnings(_validation!),
                ],
              ]),
            ),
          SectionCard(
            title: 'Lines',
            child: RunLinesTable(
              lines: run.lines,
              onOpen: (l) => context.go('/payroll/${run.id}/line/${l.id}'),
              onMarkPaid: isSuper && run.isFinal
                  ? (l) => _markPaid(context, ref, run.id, l)
                  : null,
            ),
          ),
        ]);
      },
    );
  }
}

class _Stat extends StatelessWidget {
  const _Stat(this.label, this.value, {this.highlight = false});
  final String label;
  final String value;
  final bool highlight;

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context).textTheme;
    return ConstrainedBox(
      constraints: const BoxConstraints(minWidth: 150),
      child: Card(
        margin: EdgeInsets.zero,
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(label, style: t.bodySmall?.copyWith(color: Brand.ink500)),
            const SizedBox(height: 4),
            Text(value,
                style: t.titleMedium
                    ?.copyWith(color: highlight ? Brand.brand700 : null)),
          ]),
        ),
      ),
    );
  }
}

class _ValidationWarnings extends StatelessWidget {
  const _ValidationWarnings(this.v);
  final ExportValidation v;

  @override
  Widget build(BuildContext context) {
    final rows = [
      ('Missing UAN (left out of the PF ECR file)', v.missingUan),
      ('Missing ESIC number', v.missingEsicNumber),
      ('Missing PAN (TDS deducted)', v.missingPan),
      ('Missing bank details (left out of the bank file)', v.missingBank),
    ].where((r) => r.$2.isNotEmpty);
    return InfoBanner(
      'Fix these before filing:\n${rows.map((r) => '${r.$1}: ${r.$2.join(', ')}').join('\n')}',
    );
  }
}

/// Drill-down: one line of a run shown as a payslip.
class PayrollLinePage extends ConsumerWidget {
  const PayrollLinePage({super.key, required this.runId, required this.lineId});
  final String runId;
  final String lineId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final user = ref.watch(authControllerProvider).user;
    final isSuper = user?.hasAnyRole(const [Roles.superAdmin]) ?? false;
    final async = ref.watch(payrollRunProvider(runId));
    return async.when(
      loading: () => const Center(child: CircularProgressIndicator()),
      error: (e, _) => ErrorView(
          error: e, onRetry: () => ref.invalidate(payrollRunProvider(runId))),
      data: (run) {
        final line = run.lines.where((l) => l.id == lineId).firstOrNull;
        if (line == null) {
          return const ErrorView(error: 'Payslip not found in this run.');
        }
        return PageBody(maxWidth: 800, children: [
          Row(children: [
            IconButton(
                tooltip: 'Back to run',
                onPressed: () => context.go('/payroll/$runId'),
                icon: const Icon(Icons.arrow_back)),
            Expanded(
                child: Text(run.periodLabel,
                    style: Theme.of(context).textTheme.titleLarge)),
            StatusChip(run.status),
          ]),
          const SizedBox(height: 12),
          PayslipView(line: line),
          const SizedBox(height: 12),
          Wrap(spacing: 8, children: [
            OutlinedButton.icon(
              onPressed: () => runDownload(context, () async {
                final bytes = await buildPayslipPdf(line);
                return DownloadedFile(
                    bytes: bytes,
                    filename: payslipFileName(line),
                    contentType: 'application/pdf');
              }),
              icon: const Icon(Icons.picture_as_pdf_outlined),
              label: const Text('Download PDF'),
            ),
            if (isSuper && run.isFinal && !line.isPaid)
              FilledButton.icon(
                onPressed: () => _markPaid(context, ref, runId, line),
                icon: const Icon(Icons.check),
                label: const Text('Mark as paid'),
              ),
          ]),
        ]);
      },
    );
  }
}
