/// Session payload shared by login, OTP verify, setup and refresh
/// (docs/api-contract-core.md section 2.0).
class SessionUser {
  const SessionUser({
    required this.id,
    required this.companyId,
    required this.displayName,
    required this.roles,
    this.loginId,
    this.email,
    this.mobile,
    this.employeeId,
    this.moduleAccess = const [],
    this.totpEnabled = false,
    this.forcePasswordChange = false,
  });

  final String id;
  final String companyId;
  final String? loginId;
  final String? email;
  final String? mobile;
  final String displayName;
  final List<String> roles;
  final String? employeeId;
  final List<String> moduleAccess;
  final bool totpEnabled;
  final bool forcePasswordChange;

  factory SessionUser.fromJson(Map<String, dynamic> j) => SessionUser(
        id: j['id'] as String,
        companyId: (j['companyId'] ?? '') as String,
        loginId: j['loginId'] as String?,
        email: j['email'] as String?,
        mobile: j['mobile'] as String?,
        displayName: (j['displayName'] ?? '') as String,
        roles: _strings(j['roles']),
        employeeId: j['employeeId'] as String?,
        moduleAccess: _strings(j['moduleAccess']),
        totpEnabled: j['totpEnabled'] == true,
        forcePasswordChange: j['forcePasswordChange'] == true,
      );

  SessionUser copyWith({bool? forcePasswordChange}) => SessionUser(
        id: id,
        companyId: companyId,
        loginId: loginId,
        email: email,
        mobile: mobile,
        displayName: displayName,
        roles: roles,
        employeeId: employeeId,
        moduleAccess: moduleAccess,
        totpEnabled: totpEnabled,
        forcePasswordChange: forcePasswordChange ?? this.forcePasswordChange,
      );

  bool hasAnyRole(Iterable<String> wanted) => roles.any(wanted.contains);
  bool get isSuperAdmin => roles.contains(Roles.superAdmin);
  bool get isAdminRole => hasAnyRole(
      const [Roles.superAdmin, Roles.admin, Roles.hr]); // web isAdmin()

  static List<String> _strings(Object? v) =>
      v is List ? v.map((e) => e.toString()).toList() : const [];
}

class Roles {
  const Roles._();
  static const superAdmin = 'SUPER_ADMIN';
  static const admin = 'ADMIN';
  static const hr = 'HR';
  static const employee = 'EMPLOYEE';

  static const label = {
    superAdmin: 'Super Admin',
    admin: 'Admin',
    hr: 'HR',
    employee: 'Employee',
  };
}

class Session {
  const Session({
    required this.accessToken,
    required this.user,
    this.refreshToken,
    this.forcePasswordChange = false,
    this.mustEnable2fa = false,
    this.expiresInMinutes,
  });

  final String accessToken;

  /// Present for mobile clients only. Web receives the `eitf_rt` cookie.
  final String? refreshToken;
  final bool forcePasswordChange;
  final bool mustEnable2fa;
  final int? expiresInMinutes;
  final SessionUser user;

  factory Session.fromJson(Map<String, dynamic> j) {
    final force = j['forcePasswordChange'] == true;
    final user = SessionUser.fromJson(
      (j['user'] as Map).cast<String, dynamic>(),
    );
    return Session(
      accessToken: j['accessToken'] as String,
      refreshToken: j['refreshToken'] as String?,
      forcePasswordChange: force,
      mustEnable2fa: j['mustEnable2fa'] == true,
      expiresInMinutes: (j['expiresInMinutes'] as num?)?.toInt(),
      user: force && !user.forcePasswordChange
          ? user.copyWith(forcePasswordChange: true)
          : user,
    );
  }
}
