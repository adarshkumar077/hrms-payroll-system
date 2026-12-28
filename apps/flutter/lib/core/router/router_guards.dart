import '../../features/auth/data/auth_controller.dart';
import 'app_routes.dart';

const kSplashPath = '/splash';
const kLoginPath = '/login';
const kChangePasswordPath = '/change-password';

/// Pure redirect logic (unit tested). Returns the path to redirect to, or
/// null to stay on [location].
String? guardRedirect({
  required AuthState auth,
  required String location,
  List<AppRoute>? routes,
}) {
  final uri = Uri.parse(location);
  final path = uri.path;

  // 1. Session restore still running.
  if (auth.status == AuthStatus.unknown) {
    if (path == kSplashPath) return null;
    return _withFrom(kSplashPath, location);
  }

  // 2. Signed out: only the login page is public.
  if (auth.status == AuthStatus.unauthenticated) {
    if (path == kLoginPath) return null;
    return _withFrom(kLoginPath, path == kSplashPath ? null : location);
  }

  final user = auth.user!;
  final from = uri.queryParameters['from'];

  // 3. Forced password change blocks everything else.
  if (user.forcePasswordChange) {
    return path == kChangePasswordPath ? null : kChangePasswordPath;
  }

  // 4. Signed in: leave the auth pages.
  if (path == kLoginPath || path == kSplashPath || path == kChangePasswordPath) {
    return _safeFrom(from, user, routes) ?? kHomePath;
  }

  // 5. Role-based access for registered modules.
  final route = routeFor(location, routes);
  if (route != null && !route.allows(user)) return kHomePath;

  return null;
}

String _withFrom(String target, String? from) =>
    (from == null || from == '/' || from == kLoginPath || from == kSplashPath)
        ? target
        : '$target?from=${Uri.encodeQueryComponent(from)}';

/// Only restore a deep link the user is actually allowed to open.
String? _safeFrom(String? from, user, List<AppRoute>? routes) {
  if (from == null || !from.startsWith('/') || from.startsWith('//')) {
    return null;
  }
  final route = routeFor(from, routes);
  if (route == null || !route.allows(user)) return null;
  return from;
}
