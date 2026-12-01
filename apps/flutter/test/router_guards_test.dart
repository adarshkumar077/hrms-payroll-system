import 'package:eitf_hrms/core/api/session.dart';
import 'package:eitf_hrms/core/router/router_guards.dart';
import 'package:eitf_hrms/features/auth/data/auth_controller.dart';
import 'package:flutter_test/flutter_test.dart';

AuthState signedIn(List<String> roles,
        {bool force = false, String? employeeId = 'e1'}) =>
    AuthState(
      status: AuthStatus.authenticated,
      user: SessionUser(
        id: 'u',
        companyId: 'c',
        displayName: 'T',
        roles: roles,
        employeeId: employeeId,
        forcePasswordChange: force,
      ),
    );

void main() {
  test('unknown state shows the splash and remembers the target', () {
    const s = AuthState.unknown();
    expect(guardRedirect(auth: s, location: '/employees'),
        '/splash?from=%2Femployees');
    expect(guardRedirect(auth: s, location: '/splash'), isNull);
  });

  test('signed out users are sent to login', () {
    const s = AuthState.signedOut();
    expect(guardRedirect(auth: s, location: '/payroll'),
        '/login?from=%2Fpayroll');
    expect(guardRedirect(auth: s, location: '/splash'), '/login');
    expect(guardRedirect(auth: s, location: '/login'), isNull);
  });

  test('signed in users leave login/splash for home or the saved target', () {
    final s = signedIn(['SUPER_ADMIN']);
    expect(guardRedirect(auth: s, location: '/login'), '/dashboard');
    expect(guardRedirect(auth: s, location: '/splash?from=%2Fpayroll'),
        '/payroll');
    // Unsafe or forbidden targets fall back to home.
    expect(guardRedirect(auth: s, location: '/login?from=%2F%2Fevil.com'),
        '/dashboard');
    expect(
        guardRedirect(
            auth: signedIn(['EMPLOYEE']), location: '/login?from=%2Fpayroll'),
        '/dashboard');
  });

  test('forcePasswordChange confines the user to /change-password', () {
    final s = signedIn(['EMPLOYEE'], force: true);
    expect(guardRedirect(auth: s, location: '/dashboard'), '/change-password');
    expect(guardRedirect(auth: s, location: '/login'), '/change-password');
    expect(guardRedirect(auth: s, location: '/change-password'), isNull);
  });

  test('change-password page is closed when no change is required', () {
    expect(guardRedirect(auth: signedIn(['HR']), location: '/change-password'),
        '/dashboard');
  });

  test('role-based route access', () {
    final emp = signedIn(['EMPLOYEE']);
    expect(guardRedirect(auth: emp, location: '/employees'), '/dashboard');
    expect(guardRedirect(auth: emp, location: '/payroll/runs'), '/dashboard');
    expect(guardRedirect(auth: emp, location: '/shifts'), '/dashboard');
    expect(guardRedirect(auth: emp, location: '/leave'), isNull);
    expect(guardRedirect(auth: emp, location: '/payslips'), isNull);

    expect(guardRedirect(auth: signedIn(['ADMIN']), location: '/employees'),
        isNull);
    expect(guardRedirect(auth: signedIn(['ADMIN']), location: '/shifts'),
        '/dashboard');
    expect(guardRedirect(auth: signedIn(['HR']), location: '/shifts'), isNull);
    expect(guardRedirect(auth: signedIn(['HR']), location: '/settings'), isNull);
  });

  test('self-service pages need a linked employee profile', () {
    final noProfile = signedIn(['SUPER_ADMIN'], employeeId: null);
    expect(guardRedirect(auth: noProfile, location: '/payslips'), '/dashboard');
    expect(guardRedirect(auth: signedIn(['SUPER_ADMIN']), location: '/payslips'),
        isNull);
  });
}
