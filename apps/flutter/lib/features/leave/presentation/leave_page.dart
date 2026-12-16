import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/api/session.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/page_parts.dart';
import '../../attendance/data/attendance_repository.dart';
import '../../auth/data/auth_controller.dart';
import '../data/leave_models.dart';
import '../data/leave_repository.dart';
import 'apply_leave_form.dart';
import 'leave_admin_views.dart';

String fmtDays(num d) => d == d.roundToDouble() ? '${d.toInt()}' : '$d';

Widget asyncBody<T>(AsyncValue<T> v, Widget Function(T) builder, VoidCallback retry) =>
    v.when(
      loading: () => const Center(child: CircularProgressIndicator()),
      error: (e, _) => Center(
          child: Column(mainAxisSize: MainAxisSize.min, children: [
        Text(errorMessage(e), style: const TextStyle(color: Brand.danger)),
        TextButton(onPressed: retry, child: const Text('Retry')),
      ])),
      data: builder,
    );

class LeavePage extends ConsumerWidget {
  const LeavePage({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final user = ref.watch(authControllerProvider).user;
    final isAdmin = user?.isAdminRole ?? false;
    final isHr = user?.hasAnyRole(const [Roles.superAdmin, Roles.hr]) ?? false;
    final hasEmployee = user?.employeeId != null;
    final tabs = <(String, Widget)>[
      if (hasEmployee) ('Apply & balances', const _ApplyTab()),
      if (hasEmployee) ('My applications', const MyApplicationsTab()),
      if (isAdmin) ('Approvals', const ApprovalsTab()),
      if (isHr) ('Balance sheet & ledger', const BalanceSheetTab()),
      if (isHr) ('Leave types', const LeaveTypesTab()),
    ];
    if (tabs.isEmpty) {
      return const Center(child: Text('No leave data for your account.'));
    }
    return DefaultTabController(
      length: tabs.length,
      child: Column(children: [
        TabBar(
          isScrollable: true,
          tabAlignment: TabAlignment.start,
          tabs: [for (final t in tabs) Tab(text: t.$1)],
        ),
        Expanded(child: TabBarView(children: [for (final t in tabs) t.$2])),
      ]),
    );
  }
}

class _ApplyTab extends ConsumerWidget {
  const _ApplyTab();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final types = ref.watch(leaveTypesProvider);
    final bal = ref.watch(myBalancesProvider);
    return asyncBody(
      types,
      (ts) => asyncBody(bal, (bs) {
        return ListView(
          padding: const EdgeInsets.all(16),
          children: [
            _UlobWarning(),
            Text('Balances', style: Theme.of(context).textTheme.titleMedium),
            const SizedBox(height: 8),
            Wrap(spacing: 8, runSpacing: 8, children: [
              for (final b in bs) BalanceCard(balance: b),
            ]),
            if (_hasPl(bs))
              const Padding(
                padding: EdgeInsets.only(top: 8),
                child: Text(
                    'Paid leave (PL): at most 1 PL can be approved in a calendar month. '
                    'Unused PL carries forward.',
                    key: ValueKey('pl-hint'),
                    style: TextStyle(color: Brand.ink500)),
              ),
            const SizedBox(height: 24),
            Text('Apply for leave',
                style: Theme.of(context).textTheme.titleMedium),
            const SizedBox(height: 8),
            Align(
              alignment: Alignment.centerLeft,
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 520),
                child: ApplyLeaveForm(
                  types: ts,
                  balances: bs,
                  onApplied: () {
                    ref.invalidate(myBalancesProvider);
                    ref.invalidate(myApplicationsProvider);
                  },
                ),
              ),
            ),
          ],
        );
      }, () => ref.invalidate(myBalancesProvider)),
      () => ref.invalidate(leaveTypesProvider),
    );
  }
}

bool _hasPl(List<LeaveBalance> bs) => bs.any((b) => b.type?.code == 'PL');

/// ULOB warning from the balances response, falling back to the month ledger.
class _UlobWarning extends ConsumerWidget {
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    var warn = ref.watch(myBalancesResultProvider).asData?.value.ulob;
    if (warn?.warning != true) {
      final n = DateTime.now();
      warn = ref
          .watch(monthLedgerProvider(
              (year: n.year, month: n.month, employeeId: null)))
          .asData
          ?.value
          .ulob;
    }
    if (warn?.warning != true) return const SizedBox.shrink();
    return InfoBanner(
      'ULOB warning: ${warn!.inWindow} unpaid absences in the last ${warn.windowMonths} months. '
      'The 4th ULOB and every later one is deducted as 2 days.',
      color: Brand.danger,
      icon: Icons.warning_amber_rounded,
    );
  }
}

class BalanceCard extends StatelessWidget {
  const BalanceCard({super.key, required this.balance});
  final LeaveBalance balance;

  @override
  Widget build(BuildContext context) => Container(
        width: 150,
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(
          border: Border.all(color: Brand.ink200),
          borderRadius: BorderRadius.circular(10),
        ),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(balance.type?.name ?? 'Leave',
              style: Theme.of(context).textTheme.bodySmall),
          Text(fmtDays(balance.available),
              style: Theme.of(context).textTheme.headlineSmall),
          Text('Used ${fmtDays(balance.used)}',
              style: Theme.of(context)
                  .textTheme
                  .bodySmall
                  ?.copyWith(color: Brand.ink500)),
        ]),
      );
}

Color statusColor(String s) => switch (s) {
      'APPROVED' => Brand.success,
      'REJECTED' => Brand.danger,
      'PENDING' => Brand.warning,
      _ => Brand.ink500,
    };

class MyApplicationsTab extends ConsumerWidget {
  const MyApplicationsTab({super.key});

  Future<void> _cancel(BuildContext context, WidgetRef ref, LeaveApplication a) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (_) => AlertDialog(
        title: const Text('Cancel this leave request?'),
        content: Text('${a.fromDate} to ${a.toDate}'),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context, false),
              child: const Text('Keep')),
          FilledButton(
              onPressed: () => Navigator.pop(context, true),
              child: const Text('Cancel request')),
        ],
      ),
    );
    if (ok != true) return;
    try {
      await ref.read(leaveRepoProvider).withdraw(a.id);
      ref.invalidate(myApplicationsProvider);
      ref.invalidate(myBalancesProvider);
    } catch (e) {
      if (context.mounted) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(errorMessage(e))));
      }
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    return asyncBody(
      ref.watch(myApplicationsProvider),
      (apps) => apps.isEmpty
          ? const Center(child: Text('No leave applications yet.'))
          : ListView.separated(
              itemCount: apps.length,
              separatorBuilder: (_, _) => const Divider(height: 1),
              itemBuilder: (_, i) {
                final a = apps[i];
                return ListTile(
                  title: Text(
                      '${a.type?.name ?? 'Leave'}: ${a.fromDate} to ${a.toDate}'),
                  subtitle: Text(
                      '${fmtDays(a.days)} day(s)${a.isHalfDay ? ' (${a.halfDaySession ?? ''} half)' : ''}'
                      '${(a.reason ?? '').isEmpty ? '' : ' - ${a.reason}'}'),
                  trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                    Text(a.status,
                        style: TextStyle(
                            color: statusColor(a.status),
                            fontWeight: FontWeight.w700)),
                    if (a.isPending)
                      TextButton(
                          key: ValueKey('cancel-${a.id}'),
                          onPressed: () => _cancel(context, ref, a),
                          child: const Text('Cancel')),
                  ]),
                );
              }),
      () => ref.invalidate(myApplicationsProvider),
    );
  }
}
