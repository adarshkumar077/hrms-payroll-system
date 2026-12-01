import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/util/format.dart';
import '../../../core/widgets/page_parts.dart';
import '../data/payroll_models.dart';

/// Renders one payslip (earnings, deductions, summary, net pay). Shared by
/// the admin line drill-down and the employee "My payslips" detail.
class PayslipView extends StatelessWidget {
  const PayslipView({super.key, required this.line, this.employee});
  final PayrollLine line;

  /// Overrides `line.employee` (e.g. when the line was loaded without it).
  final EmployeeRef? employee;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final emp = employee ?? line.employee;
    final period = (line.year != null && line.month != null)
        ? monthLabel(line.year!, line.month!)
        : null;
    final wide = MediaQuery.sizeOf(context).width >= 560;

    final earningsCol = _Column(
      title: 'Earnings',
      items: line.earnings,
      totalLabel: 'Gross earnings',
      total: line.gross,
    );
    final deductionsCol = _Column(
      title: 'Deductions',
      items: line.deductions,
      totalLabel: 'Total deductions',
      total: line.totalDeductions,
    );

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(20),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text('EITF Payslip', style: theme.textTheme.headlineSmall),
          const SizedBox(height: 4),
          Text(
            [
              ?period,
              if (emp != null) '${emp.code} ${emp.name}'.trim(),
              if (emp?.department != null) emp!.department!,
            ].join(' · '),
            style: theme.textTheme.bodyMedium?.copyWith(color: Brand.ink500),
          ),
          if (line.attendanceDays != null || line.lopDays > 0)
            Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Text(
                'Days present ${inrPlain(line.attendanceDays ?? 0)} · LOP days ${inrPlain(line.lopDays)}',
                style:
                    theme.textTheme.bodySmall?.copyWith(color: Brand.ink500),
              ),
            ),
          const Divider(height: 28),
          if (wide)
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Expanded(child: earningsCol),
                const SizedBox(width: 24),
                Expanded(child: deductionsCol),
              ],
            )
          else ...[
            earningsCol,
            const SizedBox(height: 16),
            deductionsCol,
          ],
          const SizedBox(height: 20),
          Container(
            padding: const EdgeInsets.all(16),
            decoration: BoxDecoration(
              color: Brand.brand50,
              borderRadius: BorderRadius.circular(12),
              border: Border.all(color: Brand.brand100),
            ),
            child: Column(children: [
              KeyValue('Gross salary', inr(line.gross)),
              KeyValue('Provident Fund (PF)', inr(line.deduction('PF'))),
              KeyValue('ESI', inr(line.deduction('ESI'))),
              KeyValue('Professional Tax (PT)', inr(line.deduction('PT'))),
              KeyValue('TDS', inr(line.deduction('TDS'))),
              KeyValue('Deposit (ESD)', inr(line.deduction('ESD'))),
              const Divider(height: 20),
              Row(children: [
                Expanded(
                    child:
                        Text('Net salary', style: theme.textTheme.titleMedium)),
                Text(inr(line.net),
                    key: const Key('payslip-net'),
                    style: theme.textTheme.titleLarge
                        ?.copyWith(color: Brand.brand700)),
              ]),
            ]),
          ),
          const SizedBox(height: 12),
          if (line.isPaid)
            StatusChip(
                'Paid ${fmtDate(line.paidAt)}${line.paidAmount != null ? ' · ${inr(line.paidAmount)}' : ''}',
                color: Brand.success)
          else
            const StatusChip('Unpaid', color: Brand.warning),
        ]),
      ),
    );
  }
}

class _Column extends StatelessWidget {
  const _Column({
    required this.title,
    required this.items,
    required this.totalLabel,
    required this.total,
  });
  final String title;
  final List<PayItem> items;
  final String totalLabel;
  final num total;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      Text(title, style: theme.textTheme.titleSmall),
      const SizedBox(height: 6),
      if (items.isEmpty)
        Text('—', style: theme.textTheme.bodyMedium)
      else
        for (final i in items) KeyValue(i.name, inr(i.amount)),
      const Divider(height: 16),
      KeyValue(totalLabel, inr(total), bold: true),
    ]);
  }
}
