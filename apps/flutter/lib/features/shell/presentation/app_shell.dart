import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/session.dart';
import '../../../core/router/app_routes.dart';
import '../../../core/theme/app_theme.dart';
import '../../auth/data/auth_controller.dart';

const double kWideBreakpoint = 900;
const double kSidebarWidth = 260;

/// Responsive scaffold: sidebar on wide screens, drawer + bottom bar on
/// phones. Items come from [appRoutes], filtered by the user's roles.
class AppShell extends ConsumerWidget {
  const AppShell({super.key, required this.location, required this.child});

  final String location;
  final Widget child;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final user = ref.watch(authControllerProvider).user;
    if (user == null) return child;
    final items = routesFor(user);
    final current = routeFor(location);
    final wide = MediaQuery.sizeOf(context).width >= kWideBreakpoint;

    if (wide) {
      return Scaffold(
        body: Row(
          children: [
            _Sidebar(items: items, current: current, user: user),
            const VerticalDivider(width: 1),
            Expanded(
              child: Column(
                children: [
                  _TopBar(title: current?.label ?? '', user: user),
                  const Divider(height: 1),
                  Expanded(child: child),
                ],
              ),
            ),
          ],
        ),
      );
    }

    // Phone: first four items in the bottom bar, the rest via "More".
    final bottom = items.take(4).toList();
    final selected = bottom.indexWhere((r) => r == current);
    return Scaffold(
      appBar: AppBar(
        title: Text(current?.label ?? 'EITF HRMS'),
        actions: [_UserMenu(user: user)],
      ),
      drawer: Drawer(
        child: SafeArea(
          child: _NavList(items: items, current: current, user: user),
        ),
      ),
      body: child,
      bottomNavigationBar: Builder(
        builder: (context) => NavigationBar(
          selectedIndex: selected < 0 ? bottom.length : selected,
          onDestinationSelected: (i) {
            if (i >= bottom.length) {
              Scaffold.of(context).openDrawer();
            } else {
              context.go(bottom[i].path);
            }
          },
          destinations: [
            for (final r in bottom)
              NavigationDestination(icon: Icon(r.icon), label: r.label),
            const NavigationDestination(
                icon: Icon(Icons.menu), label: 'More'),
          ],
        ),
      ),
    );
  }
}

class _Sidebar extends StatelessWidget {
  const _Sidebar(
      {required this.items, required this.current, required this.user});

  final List<AppRoute> items;
  final AppRoute? current;
  final SessionUser user;

  @override
  Widget build(BuildContext context) => SizedBox(
        width: kSidebarWidth,
        child: ColoredBox(
          color: Colors.white,
          child: SafeArea(
            child: _NavList(items: items, current: current, user: user),
          ),
        ),
      );
}

class _NavList extends StatelessWidget {
  const _NavList(
      {required this.items, required this.current, required this.user});

  final List<AppRoute> items;
  final AppRoute? current;
  final SessionUser user;

  @override
  Widget build(BuildContext context) {
    final groups = <String, List<AppRoute>>{};
    for (final r in items) {
      groups.putIfAbsent(r.group, () => []).add(r);
    }
    return ListView(
      padding: const EdgeInsets.fromLTRB(12, 16, 12, 16),
      children: [
        const Padding(
          padding: EdgeInsets.fromLTRB(8, 0, 8, 16),
          child: _BrandMark(),
        ),
        for (final entry in groups.entries) ...[
          Padding(
            padding: const EdgeInsets.fromLTRB(12, 12, 12, 6),
            child: Text(
              entry.key.toUpperCase(),
              style: const TextStyle(
                fontSize: 11,
                fontWeight: FontWeight.w600,
                letterSpacing: 0.8,
                color: Brand.ink400,
              ),
            ),
          ),
          for (final r in entry.value)
            _NavTile(route: r, selected: r == current),
        ],
      ],
    );
  }
}

class _NavTile extends StatelessWidget {
  const _NavTile({required this.route, required this.selected});

  final AppRoute route;
  final bool selected;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.symmetric(vertical: 1),
        child: ListTile(
          dense: true,
          selected: selected,
          selectedTileColor: Brand.brand50,
          selectedColor: Brand.brand700,
          iconColor: Brand.ink500,
          textColor: Brand.ink700,
          shape:
              RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
          leading: Icon(route.icon, size: 20),
          title: Text(route.label,
              style: const TextStyle(fontWeight: FontWeight.w500)),
          onTap: () {
            final scaffold = Scaffold.maybeOf(context);
            if (scaffold?.isDrawerOpen ?? false) Navigator.of(context).pop();
            context.go(route.path);
          },
        ),
      );
}

class _BrandMark extends StatelessWidget {
  const _BrandMark();

  @override
  Widget build(BuildContext context) => Row(
        children: [
          Container(
            width: 36,
            height: 36,
            decoration: BoxDecoration(
              gradient: Brand.gradientBanner,
              borderRadius: BorderRadius.circular(10),
            ),
            alignment: Alignment.center,
            child: const Text('E',
                style: TextStyle(
                    color: Colors.white,
                    fontWeight: FontWeight.w800,
                    fontSize: 18)),
          ),
          const SizedBox(width: 10),
          const Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text('EITF',
                  style: TextStyle(
                      fontWeight: FontWeight.w800,
                      fontSize: 16,
                      color: Brand.ink900)),
              Text('Enhancing IT Infrastructure',
                  style: TextStyle(fontSize: 10, color: Brand.ink400)),
            ],
          ),
        ],
      );
}

class _TopBar extends StatelessWidget {
  const _TopBar({required this.title, required this.user});

  final String title;
  final SessionUser user;

  @override
  Widget build(BuildContext context) => Container(
        height: 64,
        color: Colors.white,
        padding: const EdgeInsets.symmetric(horizontal: 24),
        child: Row(
          children: [
            Text(title, style: Theme.of(context).textTheme.titleLarge),
            const Spacer(),
            _UserMenu(user: user, showName: true),
          ],
        ),
      );
}

class _UserMenu extends ConsumerWidget {
  const _UserMenu({required this.user, this.showName = false});

  final SessionUser user;
  final bool showName;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final roleText = user.roles.map((r) => Roles.label[r] ?? r).join(' · ');
    final initial =
        user.displayName.isEmpty ? '?' : user.displayName[0].toUpperCase();
    return PopupMenuButton<String>(
      tooltip: 'Account',
      onSelected: (v) {
        if (v == 'logout') ref.read(authControllerProvider.notifier).logout();
      },
      itemBuilder: (_) => [
        PopupMenuItem(
          enabled: false,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(user.displayName,
                  style: const TextStyle(fontWeight: FontWeight.w600)),
              Text(roleText, style: const TextStyle(fontSize: 12)),
            ],
          ),
        ),
        const PopupMenuDivider(),
        const PopupMenuItem(
          value: 'logout',
          child: ListTile(
            dense: true,
            contentPadding: EdgeInsets.zero,
            leading: Icon(Icons.logout, size: 20),
            title: Text('Sign out'),
          ),
        ),
      ],
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 8),
        child: Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            CircleAvatar(
              radius: 16,
              backgroundColor: Brand.brand100,
              child: Text(initial,
                  style: const TextStyle(
                      color: Brand.brand700, fontWeight: FontWeight.w700)),
            ),
            if (showName) ...[
              const SizedBox(width: 10),
              Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(user.displayName,
                      style: const TextStyle(
                          fontWeight: FontWeight.w600, fontSize: 13)),
                  Text(roleText,
                      style:
                          const TextStyle(fontSize: 11, color: Brand.ink500)),
                ],
              ),
              const Icon(Icons.arrow_drop_down, color: Brand.ink500),
            ],
          ],
        ),
      ),
    );
  }
}
