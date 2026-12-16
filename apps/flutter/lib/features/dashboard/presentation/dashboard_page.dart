import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/api/session.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/util/format.dart';
import '../../../core/widgets/page_parts.dart';
import '../../auth/data/auth_controller.dart';
import '../../attendance/presentation/today_dashboard.dart';
import '../../payroll/data/payroll_models.dart';
import '../data/dashboard_repository.dart';

class DashboardPage extends ConsumerWidget {
  const DashboardPage({super.key});

  static String titleFor(SessionUser? user) {
    if (user == null) return 'Dashboard';
    if (user.isSuperAdmin) return 'Super Admin Dashboard';
    if (user.roles.contains(Roles.hr)) return 'HR Dashboard';
    if (user.roles.contains(Roles.admin)) return 'Admin Dashboard';
    return 'Employee Dashboard';
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final user = ref.watch(authControllerProvider).user;
    final theme = Theme.of(context);
    final isAdmin = user?.isAdminRole ?? false;
    final isSuper = user?.isSuperAdmin ?? false;
    final hasEmployee = user?.employeeId != null;

    final cards = <Widget>[
      if (isAdmin) ...[
        _AsyncCard<int>(
          title: 'Active employees',
          icon: Icons.people_outline,
          value: ref.watch(headcountProvider),
          onRetry: () => ref.invalidate(headcountProvider),
          builder: (n) => _Big('$n'),
          onTap: () => context.go('/employees'),
        ),
        _AsyncCard<List<Map<String, dynamic>>>(
          title: 'Departments',
          icon: Icons.apartment_outlined,
          value: ref.watch(departmentsProvider),
          onRetry: () => ref.invalidate(departmentsProvider),
          builder: (rows) => _DepartmentList(rows),
          wide: true,
        ),
      ],
      if (isSuper)
        _AsyncCard<PayrollRun?>(
          title: 'Latest payroll run',
          icon: Icons.payments_outlined,
          value: ref.watch(latestRunProvider),
          onRetry: () => ref.invalidate(latestRunProvider),
          onTap: () => context.go('/payroll'),
          builder: (run) => run == null
              ? const Text('No payroll runs yet.')
              : Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  _Big(run.periodLabel),
                  const SizedBox(height: 6),
                  Row(children: [
                    StatusChip(run.status),
                    const SizedBox(width: 8),
                    if (run.lineCount != null) Text('${run.lineCount} employees'),
                  ]),
                ]),
        ),
      if (hasEmployee) ...[
        _AsyncCard<PayrollLine?>(
          title: 'Latest payslip',
          icon: Icons.receipt_long_outlined,
          value: ref.watch(latestPayslipProvider),
          onRetry: () => ref.invalidate(latestPayslipProvider),
          onTap: () => context.go('/payslips'),
          builder: (p) => p == null
              ? const Text('No payslips yet.')
              : Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  _Big(inr(p.net)),
                  const SizedBox(height: 6),
                  Text(
                      '${p.year != null ? monthLabel(p.year!, p.month ?? 1) : ''} · ${p.isPaid ? 'Paid' : 'Unpaid'}'),
                ]),
        ),
        _AsyncCard<List<LeaveBalanceItem>>(
          title: 'Leave balance',
          icon: Icons.beach_access_outlined,
          value: ref.watch(leaveBalancesProvider),
          onRetry: () => ref.invalidate(leaveBalancesProvider),
          onTap: () => context.go('/leave'),
          builder: (list) => list.isEmpty
              ? const Text('No leave types.')
              : Column(children: [
                  for (final b in list.take(6))
                    KeyValue(b.name, inrPlain(b.available)),
                ]),
        ),
        _AsyncCard<num>(
          title: 'Security deposit (ESD)',
          icon: Icons.savings_outlined,
          value: ref.watch(depositProvider),
          onRetry: () => ref.invalidate(depositProvider),
          builder: (n) => _Big(inr(n)),
        ),
        _AsyncCard<MeHome>(
          title: 'Notifications',
          icon: Icons.notifications_none,
          value: ref.watch(meHomeProvider),
          onRetry: () => ref.invalidate(meHomeProvider),
          wide: true,
          builder: (h) =>
              Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('${h.unreadNotifications} unread'),
            if (h.announcements.isNotEmpty) ...[
              const SizedBox(height: 8),
              Text('Announcements', style: theme.textTheme.titleSmall),
              for (final a in h.announcements) Text('• $a'),
            ],
          ]),
        ),
      ],
    ];

    return PageBody(children: [
      Text(titleFor(user), style: theme.textTheme.headlineSmall),
      const SizedBox(height: 4),
      Text(
        'Welcome back${user == null ? '' : ', ${user.displayName}'}',
        style: theme.textTheme.bodyMedium?.copyWith(color: Brand.ink500),
      ),
      const SizedBox(height: 20),
      if (isAdmin) const AdminTodaySection(),
      if (hasEmployee) const MyTodaySection(),
      if (cards.isEmpty)
        const Text('Nothing to show yet. Use the navigation to open a module.')
      else
        LayoutBuilder(builder: (context, c) {
          final cols = c.maxWidth >= 900 ? 3 : (c.maxWidth >= 560 ? 2 : 1);
          final w = (c.maxWidth - (cols - 1) * 16) / cols;
          return Wrap(spacing: 16, runSpacing: 16, children: [
            for (final card in cards)
              SizedBox(
                width: card is _AsyncCard && card.wide && cols > 1
                    ? (w * 2 + 16).clamp(0, c.maxWidth).toDouble()
                    : w,
                child: card,
              ),
          ]);
        }),
    ]);
  }
}

class _Big extends StatelessWidget {
  const _Big(this.text);
  final String text;
  @override
  Widget build(BuildContext context) => Text(text,
      style: Theme.of(context)
          .textTheme
          .headlineSmall
          ?.copyWith(color: Brand.brand700));
}

class _DepartmentList extends StatelessWidget {
  const _DepartmentList(this.rows);
  final List<Map<String, dynamic>> rows;
  @override
  Widget build(BuildContext context) {
    if (rows.isEmpty) return const Text('No departments.');
    return Column(children: [
      for (final r in rows.take(8))
        KeyValue('${r['department'] ?? r['name'] ?? '—'}',
            '${r['headcount'] ?? r['count'] ?? r['employees'] ?? ''}'),
    ]);
  }
}

class _AsyncCard<T> extends StatelessWidget {
  const _AsyncCard({
    required this.title,
    required this.icon,
    required this.value,
    required this.builder,
    required this.onRetry,
    this.onTap,
    this.wide = false,
  });
  final String title;
  final IconData icon;
  final AsyncValue<T> value;
  final Widget Function(T) builder;
  final VoidCallback onRetry;
  final VoidCallback? onTap;
  final bool wide;

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context).textTheme;
    return Card(
      margin: EdgeInsets.zero,
      child: InkWell(
        borderRadius: BorderRadius.circular(12),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Icon(icon, size: 18, color: Brand.brand600),
              const SizedBox(width: 8),
              Expanded(
                  child: Text(title,
                      style: t.titleSmall?.copyWith(color: Brand.ink500))),
            ]),
            const SizedBox(height: 10),
            value.when(
              loading: () => const SizedBox(
                  height: 28,
                  child: Align(
                      alignment: Alignment.centerLeft,
                      child: SizedBox(
                          width: 18,
                          height: 18,
                          child: CircularProgressIndicator(strokeWidth: 2)))),
              error: (e, _) => Row(children: [
                Expanded(
                    child: Text(errorMessage(e),
                        style: t.bodySmall?.copyWith(color: Brand.danger))),
                TextButton(onPressed: onRetry, child: const Text('Retry')),
              ]),
              data: builder,
            ),
          ]),
        ),
      ),
    );
  }
}
