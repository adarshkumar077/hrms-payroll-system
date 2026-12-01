import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// Holds the access token in memory and the refresh token in secure storage
/// (mobile only). On web the refresh token lives in the httpOnly `eitf_rt`
/// cookie, which JavaScript cannot read, so nothing is persisted.
abstract class TokenStore {
  String? get accessToken;
  set accessToken(String? value);

  Future<String?> readRefreshToken();
  Future<void> writeRefreshToken(String? token);

  Future<void> clear() async {
    accessToken = null;
    await writeRefreshToken(null);
  }
}

class SecureTokenStore extends TokenStore {
  SecureTokenStore({FlutterSecureStorage? storage})
      : _storage = storage ?? const FlutterSecureStorage();

  static const _key = 'eitf_refresh_token';
  final FlutterSecureStorage _storage;

  @override
  String? accessToken;

  @override
  Future<String?> readRefreshToken() async {
    if (kIsWeb) return null;
    try {
      return await _storage.read(key: _key);
    } catch (_) {
      return null;
    }
  }

  @override
  Future<void> writeRefreshToken(String? token) async {
    if (kIsWeb) return;
    try {
      if (token == null) {
        await _storage.delete(key: _key);
      } else {
        await _storage.write(key: _key, value: token);
      }
    } catch (_) {
      // Storage unavailable: the user simply has to sign in again next time.
    }
  }
}

/// For tests.
class MemoryTokenStore extends TokenStore {
  MemoryTokenStore({String? refreshToken}) : _refresh = refreshToken;

  String? _refresh;

  @override
  String? accessToken;

  @override
  Future<String?> readRefreshToken() async => _refresh;

  @override
  Future<void> writeRefreshToken(String? token) async => _refresh = token;
}
