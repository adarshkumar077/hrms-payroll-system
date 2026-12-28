import '../../../core/api/api_client.dart';
import '../../../core/api/session.dart';

class OtpStatus {
  const OtpStatus({
    required this.enabled,
    this.channel,
    this.configurationError,
  });

  final bool enabled;

  /// `sms`, `email` or null.
  final String? channel;
  final String? configurationError;

  bool get isSms => channel == 'sms';

  factory OtpStatus.fromJson(Map<String, dynamic> j) => OtpStatus(
        enabled: j['enabled'] == true,
        channel: j['channel'] as String?,
        configurationError: j['configurationError'] as String?,
      );
}

class OtpRequestResult {
  const OtpRequestResult({
    required this.message,
    required this.expiresInSeconds,
    required this.resendAfterSeconds,
  });

  final String message;
  final int expiresInSeconds;
  final int resendAfterSeconds;

  factory OtpRequestResult.fromJson(Map<String, dynamic> j) =>
      OtpRequestResult(
        message: (j['message'] as String?) ??
            'If this mobile number is registered for employee login, an OTP has been sent.',
        expiresInSeconds: (j['expiresInSeconds'] as num?)?.toInt() ?? 300,
        resendAfterSeconds: (j['resendAfterSeconds'] as num?)?.toInt() ?? 30,
      );
}

class SetupStatus {
  const SetupStatus({required this.needsSetup, required this.webSetupAllowed});

  final bool needsSetup;
  final bool webSetupAllowed;

  /// Web setup is hidden when the server disables it (production).
  bool get showSetup => needsSetup && webSetupAllowed;

  factory SetupStatus.fromJson(Map<String, dynamic> j) => SetupStatus(
        needsSetup: j['needsSetup'] == true,
        webSetupAllowed: j['webSetupAllowed'] != false,
      );
}

/// Auth endpoints (contract section 2). Storing tokens is the
/// AuthController's job.
class AuthRepository {
  AuthRepository(this._api);

  final ApiClient _api;

  Future<Session> login({
    required String identifier,
    required String password,
    String? totpCode,
  }) async {
    final j = await _api.post<Map<String, dynamic>>(
      '/auth/login',
      auth: false,
      body: {
        'identifier': identifier,
        'password': password,
        if (totpCode != null && totpCode.isNotEmpty) 'totpCode': totpCode,
      },
    );
    return Session.fromJson(j);
  }

  Future<OtpStatus> otpStatus() async => OtpStatus.fromJson(
      await _api.get<Map<String, dynamic>>('/auth/otp/status', auth: false));

  Future<OtpRequestResult> requestOtp(String mobile) async =>
      OtpRequestResult.fromJson(await _api.post<Map<String, dynamic>>(
        '/auth/otp/request',
        auth: false,
        body: {'mobile': mobile},
      ));

  Future<Session> verifyOtp({
    required String mobile,
    required String code,
    String? totpCode,
  }) async {
    final j = await _api.post<Map<String, dynamic>>(
      '/auth/otp/verify',
      auth: false,
      body: {
        'mobile': mobile,
        'code': code,
        if (totpCode != null && totpCode.isNotEmpty) 'totpCode': totpCode,
      },
    );
    return Session.fromJson(j);
  }

  Future<SetupStatus> setupStatus() async => SetupStatus.fromJson(
      await _api.get<Map<String, dynamic>>('/auth/setup/status', auth: false));

  Future<Session> setupSuperAdmin({
    required String email,
    required String mobile,
    required String displayName,
    required String password,
    required String confirmPassword,
  }) async {
    final j = await _api.post<Map<String, dynamic>>(
      '/auth/setup/super-admin',
      auth: false,
      body: {
        'email': email,
        'mobile': mobile,
        'displayName': displayName,
        'password': password,
        'confirmPassword': confirmPassword,
      },
    );
    return Session.fromJson(j);
  }

  Future<SessionUser> me() async => SessionUser.fromJson(
      await _api.get<Map<String, dynamic>>('/auth/me'));

  Future<void> changePassword({
    required String currentPassword,
    required String newPassword,
    required String confirmPassword,
  }) async {
    await _api.post<dynamic>('/auth/password/change', body: {
      'currentPassword': currentPassword,
      'newPassword': newPassword,
      'confirmPassword': confirmPassword,
    });
  }

  /// Best effort: the local session is cleared regardless.
  Future<void> logout({String? refreshToken}) async {
    await _api.post<dynamic>('/auth/logout',
        body: refreshToken == null ? <String, dynamic>{} : {'refreshToken': refreshToken});
  }
}
