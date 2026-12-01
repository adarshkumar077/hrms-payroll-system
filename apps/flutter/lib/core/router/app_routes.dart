import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../features/attendance/presentation/attendance_page.dart';
import '../../features/company/presentation/company_settings_page.dart';
import '../../features/dashboard/presentation/dashboard_page.dart';
import '../../features/employees/presentation/employee_detail_page.dart';
import '../../features/employees/presentation/employee_form_page.dart';
import '../../features/employees/presentation/employee_import_page.dart';
import '../../features/employees/presentation/employees_page.dart';
import '../../features/holidays/presentation/holidays_page.dart';
import '../../features/leave/presentation/leave_page.dart';
import '../../features/payroll/presentation/payroll_page.dart';
import '../../features/payroll/presentation/payroll_run_page.dart';
import '../../features/payroll/presentation/statutory_page.dart';
import '../../features/payroll/presentation/tax_opening_page.dart';
import '../../features/payslips/presentation/payslips_page.dart';
import '../../features/profile/presentation/profile_page.dart';
import '../../features/reports/presentation/reports_page.dart';
import '../../features/shifts/presentation/shifts_page.dart';
import '../api/session.dart';

/// One entry per top-level module. This single list drives the GoRouter
/// routes, the sidebar / bottom navigation, and role-based route guards.
/// To add a screen, add an entry here (see README "How to add a feature
/// screen").
class AppRoute {
  const AppRoute({
    required this.path,
    required this.label,
    required this.icon,
    required this.group,
    required this.builder,
    this.roles,
    this.requiresEmployee = false,
    this.subRoutes = const [],
  });

  /// Absolute top-level path, e.g. `/employees`.
  final String path;
  final String label;
  final IconData icon;

  /// Sidebar section heading (same groups as apps/web navigation).
  final String group;
  final Widget Function() builder;

  /// Roles allowed to open it. null = every signed-in user.
  final Set<String>? roles;

  /// Needs a linked employee profile (self-service pages).
  final bool requiresEmployee;

  /// Nested routes with paths relative to [path], e.g. `GoRoute(path: ':id')`.
  /// They inherit this entry's role rule.
  final List<RouteBase> subRoutes;

  bool allows(SessionUser user) {
    if (requiresEmployee && user.employeeId == null) return false;
    final r = roles;
    return r == null || user.hasAnyRole(r);
  }

  bool matches(String location) {
    final p = Uri.parse(location).path;
    return p == path || p.startsWith('$path/');
  }

  GoRoute toGoRoute() => GoRoute(
        path: path,
        name: path.substring(1),
        pageBuilder: (context, state) =>
            NoTransitionPage(key: state.pageKey, child: builder()),
        routes: subRoutes,
      );
}

const _all = null;
const _admins = {Roles.superAdmin, Roles.hr, Roles.admin};

/// Mirrors the grouping and role rules of apps/web/src/lib/navigation.ts.
final List<AppRoute> appRoutes = [
  AppRoute(
    path: '/dashboard',
    label: 'Dashboard',
    icon: Icons.dashboard_outlined,
    group: 'Overview',
    roles: _all,
    builder: () => const DashboardPage(),
  ),
  AppRoute(
    path: '/employees',
    label: 'Employees',
    icon: Icons.people_outline,
    group: 'People',
    roles: _admins,
    builder: () => const EmployeesPage(),
    subRoutes: [
      GoRoute(
        path: 'new',
        builder: (_, _) => const EmployeeFormPage(),
      ),
      GoRoute(
        path: 'import',
        builder: (_, _) => const EmployeeImportPage(),
      ),
      GoRoute(
        path: ':id',
        builder: (_, s) =>
            EmployeeDetailPage(employeeId: s.pathParameters['id']!),
        routes: [
          GoRoute(
            path: 'edit',
            builder: (_, s) =>
                EmployeeFormPage(employeeId: s.pathParameters['id']),
          ),
        ],
      ),
    ],
  ),
  AppRoute(
    path: '/profile',
    label: 'My Profile',
    icon: Icons.person_outline,
    group: 'People',
    requiresEmployee: true,
    builder: () => const ProfilePage(),
  ),
  AppRoute(
    path: '/attendance',
    label: 'Attendance',
    icon: Icons.fingerprint,
    group: 'Time & Attendance',
    builder: () => const AttendancePage(),
  ),
  AppRoute(
    path: '/leave',
    label: 'Leave',
    icon: Icons.beach_access_outlined,
    group: 'Time & Attendance',
    builder: () => const LeavePage(),
  ),
  AppRoute(
    path: '/holidays',
    label: 'Holidays',
    icon: Icons.event_outlined,
    group: 'Time & Attendance',
    builder: () => const HolidaysPage(),
  ),
  AppRoute(
    path: '/shifts',
    label: 'Shifts',
    icon: Icons.schedule,
    group: 'Time & Attendance',
    roles: const {Roles.superAdmin, Roles.hr},
    builder: () => const ShiftsPage(),
  ),
  AppRoute(
    path: '/payroll',
    label: 'Payroll',
    icon: Icons.payments_outlined,
    group: 'Compensation',
    roles: _admins,
    builder: () => const PayrollPage(),
    subRoutes: [
      // Static segments first so they win over ':id'.
      GoRoute(path: 'statutory', builder: (_, _) => const StatutoryRulesPage()),
      GoRoute(path: 'tax-opening', builder: (_, _) => const TaxOpeningPage()),
      GoRoute(
        path: ':id',
        builder: (_, state) =>
            PayrollRunPage(runId: state.pathParameters['id']!),
        routes: [
          GoRoute(
            path: 'line/:lineId',
            builder: (_, state) => PayrollLinePage(
              runId: state.pathParameters['id']!,
              lineId: state.pathParameters['lineId']!,
            ),
          ),
        ],
      ),
    ],
  ),
  AppRoute(
    path: '/payslips',
    label: 'My Payslips',
    icon: Icons.receipt_long_outlined,
    group: 'Compensation',
    requiresEmployee: true,
    builder: () => const PayslipsPage(),
    subRoutes: [
      GoRoute(
        path: ':id',
        builder: (_, state) =>
            PayslipDetailPage(id: state.pathParameters['id']!),
      ),
    ],
  ),
  AppRoute(
    path: '/reports',
    label: 'Reports',
    icon: Icons.bar_chart,
    group: 'Insights',
    roles: _admins,
    builder: () => const ReportsPage(),
  ),
  AppRoute(
    path: '/settings',
    label: 'Settings',
    icon: Icons.settings_outlined,
    group: 'Settings',
    roles: const {Roles.superAdmin, Roles.hr},
    builder: () => const CompanySettingsPage(),
  ),
];

const kHomePath = '/dashboard';

/// Routes the user may see, in registry order.
List<AppRoute> routesFor(SessionUser user, [List<AppRoute>? routes]) =>
    (routes ?? appRoutes).where((r) => r.allows(user)).toList();

/// Registry entry that owns [location], or null (login, 404, ...).
AppRoute? routeFor(String location, [List<AppRoute>? routes]) {
  for (final r in routes ?? appRoutes) {
    if (r.matches(location)) return r;
  }
  return null;
}
