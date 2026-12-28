import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../features/auth/data/auth_controller.dart';
import '../../features/auth/presentation/change_password_page.dart';
import '../../features/auth/presentation/login_page.dart';
import '../../features/shell/presentation/app_shell.dart';
import 'app_routes.dart';
import 'router_guards.dart';

/// Notifies GoRouter to re-run `redirect` whenever the auth state changes.
class _AuthRefresh extends ChangeNotifier {
  void ping() => notifyListeners();
}

final routerProvider = Provider<GoRouter>((ref) {
  final refresh = _AuthRefresh();
  ref.listen<AuthState>(authControllerProvider, (_, _) => refresh.ping());
  ref.onDispose(refresh.dispose);

  final router = GoRouter(
    initialLocation: kHomePath,
    refreshListenable: refresh,
    redirect: (context, state) => guardRedirect(
      auth: ref.read(authControllerProvider),
      location: state.uri.toString(),
    ),
    routes: [
      GoRoute(
        path: kSplashPath,
        builder: (_, _) => const Scaffold(
          body: Center(child: CircularProgressIndicator()),
        ),
      ),
      GoRoute(path: kLoginPath, builder: (_, _) => const LoginPage()),
      GoRoute(
        path: kChangePasswordPath,
        builder: (_, _) => const ChangePasswordPage(),
      ),
      ShellRoute(
        builder: (context, state, child) =>
            AppShell(location: state.uri.path, child: child),
        routes: [for (final r in appRoutes) r.toGoRoute()],
      ),
    ],
    errorBuilder: (context, state) => Scaffold(
      body: Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Text('Page not found'),
            const SizedBox(height: 12),
            TextButton(
              onPressed: () => context.go(kHomePath),
              child: const Text('Go to dashboard'),
            ),
          ],
        ),
      ),
    ),
  );
  ref.onDispose(router.dispose);
  return router;
});
