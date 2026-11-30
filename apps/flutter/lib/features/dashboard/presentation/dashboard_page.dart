import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/session.dart';
import '../../../core/theme/app_theme.dart';
import '../../auth/data/auth_controller.dart';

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
    return ListView(
      padding: const EdgeInsets.all(20),
      children: [
        Text(titleFor(user), style: theme.textTheme.headlineSmall),
        const SizedBox(height: 4),
        Text(
          'Welcome back${user == null ? '' : ', ${user.displayName}'}',
          style: theme.textTheme.bodyMedium?.copyWith(color: Brand.ink500),
        ),
        const SizedBox(height: 20),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(20),
            child: Row(
              children: [
                const Icon(Icons.dashboard_customize_outlined,
                    color: Brand.brand600),
                const SizedBox(width: 12),
                Expanded(
                  child: Text(
                    'Dashboard widgets are coming soon. Use the navigation to '
                    'open a module.',
                    style: theme.textTheme.bodyMedium,
                  ),
                ),
              ],
            ),
          ),
        ),
      ],
    );
  }
}
