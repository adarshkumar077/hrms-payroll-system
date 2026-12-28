import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_client.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/util/download_action.dart';
import '../../../core/util/format.dart';
import '../../../core/widgets/page_parts.dart';
import '../../payroll/data/payroll_models.dart';
import '../../payroll/data/payroll_repository.dart';
import '../../payroll/presentation/payslip_pdf.dart';
import '../../payroll/presentation/payslip_view.dart';

/// ESS: the caller's payslips (approved / locked runs) plus payroll history.
class PayslipsPage extends ConsumerWidget {
  const PayslipsPage({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final slips = ref.watch(myPayslipsProvider);
    final history = ref.watch(myPayrollHistoryProvider);
    return PageBody(maxWidth: 900, children: [
      SectionCard(
        title: 'My payslips',
        child: slips.when(
          loading: () => const Padding(
              padding: EdgeInsets.all(16),
              child: Center(child: CircularProgressIndicator())),
          error: (e, _) => ErrorView(
              error: e, onRetry: () => ref.invalidate(myPayslipsProvider)),
          data: (list) => PayslipList(slips: list),
        ),
      ),
      SectionCard(
        title: 'Payroll history',
        child: history.when(
          loading: () => const Padding(
              padding: EdgeInsets.all(16),
              child: Center(child: CircularProgressIndicator())),
          error: (e, _) => ErrorView(
              error: e,
              onRetry: () => ref.invalidate(myPayrollHistoryProvider)),
          data: (rows) => PayrollHistoryTable(rows: rows),
        ),
      ),
    ]);
  }
}

class PayslipList extends StatelessWidget {
  const PayslipList({super.key, required this.slips, this.onOpen});
  final List<PayrollLine> slips;
  final void Function(PayrollLine)? onOpen;

  @override
  Widget build(BuildContext context) {
    if (slips.isEmpty) {
      return const Text('No payslips yet. They appear once payroll is locked.');
    }
    final t = Theme.of(context).textTheme;
    return Column(children: [
      for (final p in slips)
        ListTile(
          key: ValueKey(p.id),
          contentPadding: EdgeInsets.zero,
          title: Text(p.year != null && p.month != null
              ? monthLabel(p.year!, p.month!)
              : 'Payslip'),
          subtitle: Text(
            'Gross ${inr(p.gross)} · PF ${inr(p.deduction('PF'))} · TDS ${inr(p.deduction('TDS'))}',
            style: t.bodySmall?.copyWith(color: Brand.ink500),
          ),
          trailing: Column(
              mainAxisAlignment: MainAxisAlignment.center,
              crossAxisAlignment: CrossAxisAlignment.end,
              children: [
                Text(inr(p.net),
                    style: t.titleSmall?.copyWith(color: Brand.brand700)),
                Text(p.isPaid ? 'Paid ${fmtDate(p.paidAt)}' : 'Unpaid',
                    style: t.bodySmall?.copyWith(
                        color: p.isPaid ? Brand.success : Brand.warning)),
              ]),
          onTap: () =>
              onOpen != null ? onOpen!(p) : context.go('/payslips/${p.id}'),
        ),
    ]);
  }
}

class PayrollHistoryTable extends StatelessWidget {
  const PayrollHistoryTable({super.key, required this.rows});
  final List<PayrollHistoryEntry> rows;

  @override
  Widget build(BuildContext context) {
    if (rows.isEmpty) return const Text('No payroll history.');
    return SingleChildScrollView(
      scrollDirection: Axis.horizontal,
      child: DataTable(columns: const [
        DataColumn(label: Text('Period')),
        DataColumn(label: Text('Status')),
        DataColumn(label: Text('Gross'), numeric: true),
        DataColumn(label: Text('PF'), numeric: true),
        DataColumn(label: Text('TDS'), numeric: true),
        DataColumn(label: Text('Net'), numeric: true),
      ], rows: [
        for (final r in rows)
          DataRow(cells: [
            DataCell(Text(monthLabel(r.year, r.month))),
            DataCell(Text(r.status)),
            DataCell(Text(inr(r.gross))),
            DataCell(Text(inr(r.pf))),
            DataCell(Text(inr(r.tds))),
            DataCell(Text(inr(r.net))),
          ]),
      ]),
    );
  }
}

/// One payslip with PDF download.
class PayslipDetailPage extends ConsumerWidget {
  const PayslipDetailPage({super.key, required this.id});
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final async = ref.watch(myPayslipProvider(id));
    return async.when(
      loading: () => const Center(child: CircularProgressIndicator()),
      error: (e, _) => ErrorView(
          error: e, onRetry: () => ref.invalidate(myPayslipProvider(id))),
      data: (line) => PageBody(maxWidth: 800, children: [
        Row(children: [
          IconButton(
              tooltip: 'Back to payslips',
              onPressed: () => context.go('/payslips'),
              icon: const Icon(Icons.arrow_back)),
          const Spacer(),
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
        ]),
        const SizedBox(height: 8),
        PayslipView(line: line),
      ]),
    );
  }
}
