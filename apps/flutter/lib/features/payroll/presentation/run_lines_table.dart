import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/util/format.dart';
import '../../../core/widgets/page_parts.dart';
import '../data/payroll_models.dart';

/// Run detail lines: a data table on wide screens, cards on phones.
class RunLinesTable extends StatelessWidget {
  const RunLinesTable({
    super.key,
    required this.lines,
    required this.onOpen,
    this.onMarkPaid,
    this.busyLineId,
  });

  final List<PayrollLine> lines;
  final void Function(PayrollLine line) onOpen;

  /// Null hides the "Mark paid" action (run not final / no permission).
  final void Function(PayrollLine line)? onMarkPaid;
  final String? busyLineId;

  @override
  Widget build(BuildContext context) {
    if (lines.isEmpty) {
      return const Padding(
        padding: EdgeInsets.all(16),
        child: Text('No employees in this run.'),
      );
    }
    final wide = MediaQuery.sizeOf(context).width >= 900;
    return wide ? _table(context) : _cards(context);
  }

  Widget _paidCell(PayrollLine l) {
    if (l.isPaid) return const StatusChip('Paid', color: Brand.success);
    if (onMarkPaid == null) return const Text('—');
    return TextButton(
      onPressed: busyLineId == l.id ? null : () => onMarkPaid!(l),
      child: Text(busyLineId == l.id ? 'Marking…' : 'Mark paid'),
    );
  }

  Widget _table(BuildContext context) {
    DataCell money(num v) =>
        DataCell(Align(alignment: Alignment.centerRight, child: Text(inr(v))));
    DataColumn col(String l, {bool numeric = true}) =>
        DataColumn(label: Text(l), numeric: numeric);
    return SingleChildScrollView(
      scrollDirection: Axis.horizontal,
      child: DataTable(
        showCheckboxColumn: false,
        columns: [
          col('Employee', numeric: false),
          col('Gross'),
          col('PF'),
          col('ESI'),
          col('PT'),
          col('TDS'),
          col('LOP days'),
          col('Deductions'),
          col('Net'),
          col('Paid', numeric: false),
        ],
        rows: [
          for (final l in lines)
            DataRow(
              key: ValueKey(l.id),
              onSelectChanged: (_) => onOpen(l),
              cells: [
                DataCell(Text(
                    '${l.employee?.code ?? ''} ${l.employee?.name ?? ''}'
                        .trim())),
                money(l.gross),
                money(l.deduction('PF')),
                money(l.deduction('ESI')),
                money(l.deduction('PT')),
                money(l.deduction('TDS')),
                DataCell(Text(inrPlain(l.lopDays))),
                money(l.totalDeductions),
                DataCell(Text(inr(l.net),
                    style: const TextStyle(fontWeight: FontWeight.w700))),
                DataCell(_paidCell(l)),
              ],
            ),
        ],
      ),
    );
  }

  Widget _cards(BuildContext context) {
    final t = Theme.of(context).textTheme;
    return Column(children: [
      for (final l in lines)
        Card(
          margin: const EdgeInsets.only(bottom: 8),
          child: InkWell(
            borderRadius: BorderRadius.circular(12),
            onTap: () => onOpen(l),
            child: Padding(
              padding: const EdgeInsets.all(12),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Row(children: [
                  Expanded(
                      child: Text(
                          '${l.employee?.code ?? ''} ${l.employee?.name ?? ''}'
                              .trim(),
                          style: t.titleSmall)),
                  Text(inr(l.net),
                      style: t.titleSmall?.copyWith(color: Brand.brand700)),
                ]),
                const SizedBox(height: 4),
                Text(
                  'Gross ${inr(l.gross)} · Ded ${inr(l.totalDeductions)} · LOP ${inrPlain(l.lopDays)}d',
                  style: t.bodySmall?.copyWith(color: Brand.ink500),
                ),
                Text(
                  'PF ${inr(l.deduction('PF'))} · ESI ${inr(l.deduction('ESI'))} · PT ${inr(l.deduction('PT'))} · TDS ${inr(l.deduction('TDS'))}',
                  style: t.bodySmall?.copyWith(color: Brand.ink500),
                ),
                Align(alignment: Alignment.centerRight, child: _paidCell(l)),
              ]),
            ),
          ),
        ),
    ]);
  }
}
