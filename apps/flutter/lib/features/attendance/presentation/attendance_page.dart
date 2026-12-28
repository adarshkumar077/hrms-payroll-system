import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../auth/data/auth_controller.dart';
import 'admin_views.dart';
import 'ledger_view.dart';
import 'my_attendance_view.dart';

/// Attendance module. Everyone with an employee profile gets "My attendance"
/// (calendar + punch); HR/Admin additionally get daily marking, the monthly
/// grid and the team view.
class AttendancePage extends ConsumerWidget {
  const AttendancePage({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final user = ref.watch(authControllerProvider).user;
    final isAdmin = user?.isAdminRole ?? false;
    final hasEmployee = user?.employeeId != null;
    final tabs = <(String, Widget)>[
      if (hasEmployee) ('My attendance', const MyAttendanceView()),
      if (hasEmployee || isAdmin)
        (isAdmin ? 'Daily earnings' : 'My earnings', const LedgerView()),
      if (isAdmin) ('Daily marking', const DailyMarkingView()),
      if (isAdmin) ('Monthly grid', const MonthlyGridView()),
      if (isAdmin) ('Team', const TeamView()),
    ];
    if (tabs.isEmpty) {
      return const Center(child: Text('No attendance data for your account.'));
    }
    if (tabs.length == 1) return tabs.first.$2;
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
