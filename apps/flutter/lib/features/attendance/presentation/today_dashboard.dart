import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/util/dates.dart';
import '../../../core/util/format.dart';
import '../../../core/util/open_link.dart';
import '../../../core/widgets/async_body.dart';
import '../../../core/widgets/page_parts.dart';
import '../../dashboard/data/dashboard_repository.dart';
import '../data/attendance_models.dart';
import '../data/attendance_repository.dart';
import '../data/ledger_models.dart';
import 'ledger_view.dart';

class _Stat extends StatelessWidget {
  const _Stat(this.label, this.value, {this.color = Brand.brand700});
  final String label;
  final String value;
  final Color color;

  @override
  Widget build(BuildContext context) => Container(
        width: 140,
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(
          border: Border.all(color: Brand.ink200),
          borderRadius: BorderRadius.circular(10),
        ),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(value,
              style: Theme.of(context)
                  .textTheme
                  .headlineSmall
                  ?.copyWith(color: color)),
          Text(label,
              style: Theme.of(context)
                  .textTheme
                  .bodySmall
                  ?.copyWith(color: Brand.ink500)),
        ]),
      );
}

String _c(num v) => v == v.roundToDouble() ? '${v.toInt()}' : '$v';

/// SA / HR / ADMIN: today's headcount cards, earnings and per-employee list.
class AdminTodaySection extends ConsumerWidget {
  const AdminTodaySection({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final v = ref.watch(todayDashboardProvider);
    return SectionCard(
      title: "Today's attendance",
      trailing: IconButton(
          tooltip: 'Refresh',
          icon: const Icon(Icons.refresh),
          onPressed: () => ref.invalidate(todayDashboardProvider)),
      child: v.when(
        loading: () => const Padding(
            padding: EdgeInsets.all(24),
            child: Center(child: CircularProgressIndicator())),
        error: (e, _) => ErrorBanner(
            message: errorMessage(e),
            onRetry: () => ref.invalidate(todayDashboardProvider)),
        data: (d) => TodayDashboardView(data: d),
      ),
    );
  }
}

class TodayDashboardView extends StatelessWidget {
  const TodayDashboardView({super.key, required this.data});
  final TodayDashboard data;

  @override
  Widget build(BuildContext context) {
    final d = data;
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      Wrap(spacing: 8, runSpacing: 8, children: [
        _Stat('Total employees', _c(d.count('totalEmployees'))),
        _Stat('Present', _c(d.count('present')), color: Brand.success),
        _Stat('Absent', _c(d.count('absent')), color: Brand.danger),
        _Stat('Half day', _c(d.count('halfDay')), color: AttStatus.color('HD')),
        _Stat('Late', _c(d.count('late')), color: Brand.warning),
        _Stat('On leave', _c(d.count('onLeave'))),
        _Stat('Weekly off', _c(d.count('weeklyOff')), color: Brand.ink500),
        _Stat('Holidays', _c(d.count('holiday')), color: AttStatus.color('H')),
        _Stat('Missing check-outs', _c(d.count('missingCheckouts')),
            color: Brand.danger),
        _Stat("Today's earnings", inrOrDash(d.todaysEarnings)),
      ]),
      const SizedBox(height: 12),
      if (d.employees.isEmpty)
        const Text('No employees to show.')
      else
        for (final e in d.employees) _TodayRow(e: e),
    ]);
  }
}

class _TodayRow extends StatelessWidget {
  const _TodayRow({required this.e});
  final TodayEmployee e;

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context).textTheme;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 6),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('${e.name}${e.code.isEmpty ? '' : ' (${e.code})'}',
                style: t.bodyMedium?.copyWith(fontWeight: FontWeight.w600)),
            Text(
                'In ${timeOf(e.inTime)}  Out ${timeOf(e.outTime)}'
                '${e.isLate ? '  ·  late ${e.lateMinutes} min' : ''}',
                style: t.bodySmall?.copyWith(color: Brand.ink500)),
            Wrap(spacing: 6, runSpacing: 4, children: [
              if (e.missingCheckout)
                const StatusChip('Missing checkout', color: Brand.danger),
              if ((e.checkInMapsUrl ?? '').isNotEmpty)
                ActionChip(
                  key: ValueKey('today-in-${e.employeeId}'),
                  avatar: const Icon(Icons.place_outlined, size: 16),
                  label: const Text('In map'),
                  visualDensity: VisualDensity.compact,
                  onPressed: () => openLink(e.checkInMapsUrl!),
                ),
              if ((e.checkOutMapsUrl ?? '').isNotEmpty)
                ActionChip(
                  key: ValueKey('today-out-${e.employeeId}'),
                  avatar: const Icon(Icons.place_outlined, size: 16),
                  label: const Text('Out map'),
                  visualDensity: VisualDensity.compact,
                  onPressed: () => openLink(e.checkOutMapsUrl!),
                ),
            ]),
          ]),
        ),
        Column(crossAxisAlignment: CrossAxisAlignment.end, children: [
          StatusChip(e.statusLabel.isEmpty ? AttStatus.label(e.status) : e.statusLabel,
              color: AttStatus.color(e.status)),
          const SizedBox(height: 4),
          Text(inrOrDash(e.earning), style: t.bodySmall),
        ]),
      ]),
    );
  }
}

/// Employee dashboard: today, this month and PL balance.
class MyTodaySection extends ConsumerWidget {
  const MyTodaySection({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final now = DateTime.now();
    final q = (year: now.year, month: now.month, employeeId: null as String?);
    final ledger = ref.watch(monthLedgerProvider(q));
    final balances = ref.watch(leaveBalancesProvider);
    return SectionCard(
      title: 'My day and month',
      child: ledger.when(
        loading: () => const Padding(
            padding: EdgeInsets.all(24),
            child: Center(child: CircularProgressIndicator())),
        error: (e, _) => ErrorBanner(
            message: errorMessage(e),
            onRetry: () => ref.invalidate(monthLedgerProvider)),
        data: (l) {
          final today = l.dayOf(dateKey(now));
          final pl = balances.asData?.value
              .where((b) => b.code == 'PL')
              .map((b) => b.available)
              .firstOrNull;
          return MyTodayView(
              ledger: l, today: today, plBalance: pl, plLoaded: balances.hasValue);
        },
      ),
    );
  }
}

class MyTodayView extends StatelessWidget {
  const MyTodayView(
      {super.key,
      required this.ledger,
      required this.today,
      this.plBalance,
      this.plLoaded = true});
  final EmployeeLedger ledger;
  final LedgerDay? today;
  final num? plBalance;
  final bool plLoaded;

  @override
  Widget build(BuildContext context) {
    final l = ledger;
    final d = today;
    final late = d == null ? null : lateLabel(d);
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      if (l.ulob?.warning == true)
        InfoBanner(
          'ULOB warning: you have ${l.ulob!.inWindow} unpaid absences in the last '
          '${l.ulob!.windowMonths} months. From the 4th, each ULOB costs 2 days of pay.',
          color: Brand.danger,
          icon: Icons.warning_amber_rounded,
        ),
      Wrap(spacing: 8, runSpacing: 8, children: [
        StatusChip(d == null ? 'No entry yet' : d.label,
            color: AttStatus.color(d?.status ?? 'NONE')),
        if (late != null) StatusChip(late, color: Brand.warning),
        if (d?.missingCheckout == true)
          const StatusChip('Missing checkout', color: Brand.danger),
      ]),
      const SizedBox(height: 8),
      KeyValue('Check-in', timeOf(d?.checkInAt)),
      KeyValue('Check-out', timeOf(d?.checkOutAt)),
      KeyValue('Working hours', minutesLabel(d?.workMinutes)),
      KeyValue("Today's earning", inrOrDash(d?.earning)),
      const Divider(height: 24),
      Wrap(spacing: 8, runSpacing: 8, children: [
        _Stat('Late marks', _c(l.count('late')), color: Brand.warning),
        _Stat('Present', _c(l.count('present')), color: Brand.success),
        _Stat('Absent', _c(l.count('absent')), color: Brand.danger),
        _Stat('Half days', _c(l.count('halfDays')), color: AttStatus.color('HD')),
        _Stat('PL balance',
            plBalance != null ? _c(plBalance!) : (plLoaded ? '0' : '…'),
            color: AttStatus.color('PL')),
        _Stat('Earned so far', inrOrDash(l.totalEarnings)),
      ]),
    ]);
  }
}
