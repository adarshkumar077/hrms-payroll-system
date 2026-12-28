import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/util/dates.dart';
import '../../../core/util/format.dart';
import '../../../core/widgets/async_body.dart';
import '../../../core/widgets/page_parts.dart';
import '../../auth/data/auth_controller.dart';
import '../data/attendance_models.dart';
import '../data/attendance_repository.dart';
import '../data/ledger_models.dart';
import 'attendance_day_sheet.dart';

/// "Late #3 -> Half day" style label for a day, or null when not late.
String? lateLabel(LedgerDay d) {
  if (!d.isLate && !d.lateConverted) return null;
  final n = d.lateNo == null ? '' : ' #${d.lateNo}';
  return d.lateConverted ? 'Late$n → Half day' : 'Late$n';
}

/// Daily earnings for one month. Employees see their own; SA/HR/ADMIN pick an
/// employee and can tap a day to edit it.
class LedgerView extends ConsumerStatefulWidget {
  const LedgerView({super.key});

  @override
  ConsumerState<LedgerView> createState() => _LedgerViewState();
}

class _LedgerViewState extends ConsumerState<LedgerView> {
  late DateTime _month;
  String? _employeeId;

  @override
  void initState() {
    super.initState();
    final n = DateTime.now();
    _month = DateTime(n.year, n.month);
    _employeeId = ref.read(authControllerProvider).user?.employeeId;
  }

  void _shift(int d) =>
      setState(() => _month = DateTime(_month.year, _month.month + d));

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(authControllerProvider).user;
    final admin = user?.isAdminRole ?? false;
    final options = admin ? ref.watch(employeeOptionsProvider) : null;
    final employeeId = admin ? _employeeId : null;
    final q = (year: _month.year, month: _month.month, employeeId: employeeId);

    return ListView(padding: const EdgeInsets.all(16), children: [
      Row(children: [
        IconButton(
            tooltip: 'Previous month',
            onPressed: () => _shift(-1),
            icon: const Icon(Icons.chevron_left)),
        Expanded(
            child: Center(
                child: Text(DateFormat('MMMM yyyy').format(_month),
                    style: Theme.of(context).textTheme.titleMedium))),
        IconButton(
            tooltip: 'Next month',
            onPressed: () => _shift(1),
            icon: const Icon(Icons.chevron_right)),
      ]),
      if (admin)
        Padding(
          padding: const EdgeInsets.only(bottom: 12),
          child: options!.when(
            loading: () => const LinearProgressIndicator(),
            error: (e, _) => ErrorBanner(
                message: errorMessage(e),
                onRetry: () => ref.invalidate(employeeOptionsProvider)),
            data: (list) => DropdownButtonFormField<String>(
              key: const ValueKey('ledger-employee'),
              initialValue: list.any((e) => e.id == _employeeId) ? _employeeId : null,
              isExpanded: true,
              decoration: const InputDecoration(labelText: 'Employee'),
              items: [
                for (final e in list)
                  DropdownMenuItem(
                      value: e.id,
                      child: Text('${e.name} (${e.employeeCode})',
                          overflow: TextOverflow.ellipsis)),
              ],
              onChanged: (v) => setState(() => _employeeId = v),
            ),
          ),
        ),
      if (admin && employeeId == null)
        const Padding(
            padding: EdgeInsets.all(24),
            child: Center(child: Text('Choose an employee to see daily earnings.')))
      else
        ref.watch(monthLedgerProvider(q)).when(
              loading: () => const Padding(
                  padding: EdgeInsets.all(32),
                  child: Center(child: CircularProgressIndicator())),
              error: (e, _) => ErrorBanner(
                  message: errorMessage(e),
                  onRetry: () => ref.invalidate(monthLedgerProvider)),
              data: (l) => LedgerBody(
                  ledger: l,
                  canEdit: admin,
                  onChanged: () => ref.invalidate(monthLedgerProvider)),
            ),
    ]);
  }
}

class LedgerBody extends StatelessWidget {
  const LedgerBody(
      {super.key, required this.ledger, this.canEdit = false, this.onChanged});
  final EmployeeLedger ledger;
  final bool canEdit;
  final VoidCallback? onChanged;

  @override
  Widget build(BuildContext context) {
    final l = ledger;
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      if (l.ulob?.warning == true)
        InfoBanner(
          'ULOB warning: ${l.ulob!.inWindow} unpaid absences in the last '
          '${l.ulob!.windowMonths} months. The 4th and every later ULOB is deducted as 2 days.',
          color: Brand.danger,
          icon: Icons.warning_amber_rounded,
        ),
      LedgerSummary(ledger: l),
      const SizedBox(height: 12),
      LedgerAmounts(ledger: l),
      const SizedBox(height: 12),
      SectionCard(
        title: 'Day by day',
        child: Column(children: [
          for (final d in l.days)
            _DayRow(
              day: d,
              onTap: () => _open(context, d),
            ),
        ]),
      ),
    ]);
  }

  Future<void> _open(BuildContext context, LedgerDay d) async {
    if (canEdit) {
      final saved = await showAttendanceDaySheet(context,
          employeeId: ledger.employee.id,
          employeeName: ledger.employee.name,
          date: d.date);
      if (saved == true) onChanged?.call();
      return;
    }
    if (!context.mounted) return;
    await showDialog<void>(
      context: context,
      builder: (_) => AlertDialog(
        title: Text('${d.dayName} ${d.date}'),
        content: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text('Status: ${d.label}'),
              if (d.holidayName != null) Text('Holiday: ${d.holidayName}'),
              Text('In: ${timeOf(d.checkInAt)}   Out: ${timeOf(d.checkOutAt)}'),
              Text('Worked: ${minutesLabel(d.workMinutes)}'),
              Text('Earning: ${inrOrDash(d.earning)}'),
            ]),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context),
              child: const Text('Close'))
        ],
      ),
    );
  }
}

class _DayRow extends StatelessWidget {
  const _DayRow({required this.day, required this.onTap});
  final LedgerDay day;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final d = day;
    final late = lateLabel(d);
    final t = Theme.of(context).textTheme;
    return InkWell(
      key: ValueKey('ledger-day-${d.date}'),
      onTap: onTap,
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: 8),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          SizedBox(
            width: 52,
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('${d.day}', style: t.titleMedium),
              Text(d.dayName.length > 3 ? d.dayName.substring(0, 3) : d.dayName,
                  style: t.bodySmall?.copyWith(color: Brand.ink500)),
            ]),
          ),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Wrap(spacing: 6, runSpacing: 4, children: [
                StatusChip(d.label, color: AttStatus.color(d.status)),
                if (late != null) StatusChip(late, color: Brand.warning),
                if (d.missingCheckout)
                  const StatusChip('Missing checkout', color: Brand.danger),
                if (d.override)
                  const StatusChip('Set by admin', color: Brand.brand600),
                if (!d.counted) const StatusChip('Not counted', color: Brand.ink500),
                if ((d.ulobPenaltyDays) > 0)
                  StatusChip('ULOB #${d.ulobNo ?? ''} +${d.ulobPenaltyDays} day penalty',
                      color: Brand.danger),
              ]),
              if (d.holidayName != null)
                Text(d.holidayName!, style: t.bodySmall),
              if (d.checkInAt != null || d.checkOutAt != null)
                Text('In ${timeOf(d.checkInAt)}  Out ${timeOf(d.checkOutAt)}'
                    '${d.workMinutes != null ? '  ·  ${minutesLabel(d.workMinutes)}' : ''}',
                    style: t.bodySmall?.copyWith(color: Brand.ink500)),
            ]),
          ),
          Text(inrOrDash(d.earning),
              key: ValueKey('ledger-earning-${d.date}'),
              style: t.bodyMedium?.copyWith(fontWeight: FontWeight.w600)),
        ]),
      ),
    );
  }
}

String _n(num? v) => v == null ? '—' : (v == v.roundToDouble() ? '${v.toInt()}' : '$v');

/// Counts, paid days and salary headline for the month.
class LedgerSummary extends StatelessWidget {
  const LedgerSummary({super.key, required this.ledger});
  final EmployeeLedger ledger;

  static const _items = [
    ('present', 'Present'),
    ('late', 'Late'),
    ('absent', 'Absent'),
    ('halfDays', 'Half days'),
    ('lateHalfDays', 'Late → Half day'),
    ('paidLeave', 'Paid leave'),
    ('ulob', 'ULOB'),
    ('ulobPenaltyDays', 'ULOB penalty days'),
    ('paidHolidays', 'Paid holidays'),
    ('unpaidHolidays', 'Unpaid holidays'),
    ('paidWeeklyOffs', 'Paid week offs'),
    ('unpaidWeeklyOffs', 'Unpaid week offs'),
    ('missingCheckouts', 'Missing checkouts'),
  ];

  @override
  Widget build(BuildContext context) {
    final l = ledger;
    Widget tile(String label, String value) => Container(
          width: 112,
          padding: const EdgeInsets.all(10),
          decoration: BoxDecoration(
            border: Border.all(color: Brand.ink200),
            borderRadius: BorderRadius.circular(10),
          ),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(value, style: Theme.of(context).textTheme.titleLarge),
            Text(label,
                style: Theme.of(context)
                    .textTheme
                    .bodySmall
                    ?.copyWith(color: Brand.ink500)),
          ]),
        );
    return SectionCard(
      title: '${l.employee.name} · ${monthLabel(l.year, l.month)}',
      child: Wrap(spacing: 8, runSpacing: 8, children: [
        tile('Paid days', _n(l.paidDays)),
        tile('Unpaid days', _n(l.unpaidDays)),
        tile('Daily salary', inrOrDash(l.dailySalary)),
        for (final (k, label) in _items)
          if (l.counts.containsKey(k)) tile(label, _n(l.counts[k])),
      ]),
    );
  }
}

/// Earnings, incentive, each deduction separately and net payable.
class LedgerAmounts extends StatelessWidget {
  const LedgerAmounts({super.key, required this.ledger});
  final EmployeeLedger ledger;

  @override
  Widget build(BuildContext context) {
    final l = ledger;
    final e = l.earnings;
    final d = l.deductions;
    final inc = l.incentive;
    final t = Theme.of(context).textTheme;
    return SectionCard(
      title: 'Month earnings',
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        KeyValue('Monthly gross', inrOrDash(l.grossMonthly)),
        KeyValue('Earnings for paid days', inrOrDash(e?.base)),
        if (inc != null)
          KeyValue(
              inc.eligible ? 'Incentive (eligible)' : 'Incentive (not eligible)',
              inrOrDash(inc.eligible ? (inc.amount ?? e?.incentive) : e?.incentive)),
        if (inc != null && !inc.eligible && inc.reasons.isNotEmpty)
          Padding(
            padding: const EdgeInsets.only(bottom: 4),
            child: Text(inc.reasons.join('\n'),
                key: const ValueKey('incentive-reasons'),
                style: t.bodySmall?.copyWith(color: Brand.ink500)),
          ),
        for (final x in e?.extra ?? const <NamedAmount>[])
          KeyValue(x.name, inrOrDash(x.amount)),
        if (e != null) ...[
          if ((e.absentDeduction ?? 0) != 0)
            KeyValue('Absent (reduction)', inrOrDash(e.absentDeduction)),
          if ((e.halfDayDeduction ?? 0) != 0)
            KeyValue('Half day (reduction)', inrOrDash(e.halfDayDeduction)),
          if ((e.lateHalfDayDeduction ?? 0) != 0)
            KeyValue('Late half day (reduction)', inrOrDash(e.lateHalfDayDeduction)),
          if ((e.ulobDeduction ?? 0) != 0)
            KeyValue('ULOB (reduction)', inrOrDash(e.ulobDeduction)),
        ],
        KeyValue('Total earnings', inrOrDash(l.totalEarnings), bold: true),
        const Divider(height: 24),
        Text('Deductions', style: t.titleSmall),
        const SizedBox(height: 4),
        KeyValue('PF', inrOrDash(d?.pf)),
        KeyValue(
            d?.tdsBasis == null ? 'TDS' : 'TDS (on ${d!.tdsBasis})', inrOrDash(d?.tds)),
        KeyValue('Security deposit (ESD)', inrOrDash(d?.esd)),
        KeyValue('ESI', inrOrDash(d?.esi)),
        KeyValue('Professional tax', inrOrDash(d?.pt)),
        for (final x in d?.other ?? const <NamedAmount>[])
          KeyValue(x.name, inrOrDash(x.amount)),
        KeyValue('Total deductions', inrOrDash(l.totalDeductions), bold: true),
        const Divider(height: 24),
        KeyValue('Net payable', inrOrDash(l.netPayable), bold: true),
        if (!l.hasSalary)
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Text('No salary is configured for this employee, so amounts are not shown.',
                style: t.bodySmall?.copyWith(color: Brand.ink500)),
          ),
      ]),
    );
  }
}
