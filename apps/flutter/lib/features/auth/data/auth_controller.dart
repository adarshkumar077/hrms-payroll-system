import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/session.dart';
import '../../../core/api/token_store.dart';
import 'auth_repository.dart';

enum AuthStatus { unknown, unauthenticated, authenticated }

class AuthState {
  const AuthState({
    required this.status,
    this.user,
    this.mustEnable2fa = false,
  });

  const AuthState.unknown() : this(status: AuthStatus.unknown);
  const AuthState.signedOut() : this(status: AuthStatus.unauthenticated);

  final AuthStatus status;
  final SessionUser? user;
  final bool mustEnable2fa;

  bool get isAuthenticated => status == AuthStatus.authenticated;
  bool get forcePasswordChange => user?.forcePasswordChange ?? false;
}

// --- providers --------------------------------------------------------------

final tokenStoreProvider = Provider<TokenStore>((ref) => SecureTokenStore());

final apiClientProvider = Provider<ApiClient>((ref) {
  final client = ApiClient.create(
    tokens: ref.watch(tokenStoreProvider),
    onPasswordChangeRequired: () =>
        ref.read(authControllerProvider.notifier).markPasswordChangeRequired(),
  );
  client.refresher.onRefreshed =
      (s) => ref.read(authControllerProvider.notifier).applySession(s);
  client.refresher.onExpired =
      () => ref.read(authControllerProvider.notifier).sessionExpired();
  return client;
});

final authRepositoryProvider =
    Provider<AuthRepository>((ref) => AuthRepository(ref.watch(apiClientProvider)));

final authControllerProvider =
    NotifierProvider<AuthController, AuthState>(AuthController.new);

// --- controller -------------------------------------------------------------

class AuthController extends Notifier<AuthState> {
  @override
  AuthState build() {
    // Silent refresh on app start (restores the session from the cookie on
    // web, or from secure storage on mobile).
    Future.microtask(restore);
    return const AuthState.unknown();
  }

  Future<void> restore() async {
    final ok = await ref.read(apiClientProvider).refresher.refresh();
    // On success onRefreshed already set the state.
    if (!ok && state.status == AuthStatus.unknown) {
      state = const AuthState.signedOut();
    }
  }

  /// Store the tokens from a login/OTP/setup response and sign in.
  Future<void> acceptSession(Session s) async {
    final tokens = ref.read(tokenStoreProvider);
    tokens.accessToken = s.accessToken;
    if (s.refreshToken != null) await tokens.writeRefreshToken(s.refreshToken);
    applySession(s);
  }

  /// Update state only (tokens already stored).
  void applySession(Session s) {
    state = AuthState(
      status: AuthStatus.authenticated,
      user: s.user,
      mustEnable2fa: s.mustEnable2fa,
    );
  }

  void markPasswordChangeRequired() {
    final u = state.user;
    if (u != null && !u.forcePasswordChange) {
      state = AuthState(
        status: AuthStatus.authenticated,
        user: u.copyWith(forcePasswordChange: true),
        mustEnable2fa: state.mustEnable2fa,
      );
    }
  }

  /// Called after a successful password change.
  Future<void> reloadUser() async {
    final user = await ref.read(authRepositoryProvider).me();
    state = AuthState(
      status: AuthStatus.authenticated,
      user: user,
      mustEnable2fa: state.mustEnable2fa,
    );
  }

  void sessionExpired() {
    state = const AuthState.signedOut();
  }

  Future<void> logout() async {
    final tokens = ref.read(tokenStoreProvider);
    final refresh = await tokens.readRefreshToken();
    try {
      await ref.read(authRepositoryProvider).logout(refreshToken: refresh);
    } catch (_) {
      // Ignore: clear locally regardless.
    }
    await tokens.clear();
    state = const AuthState.signedOut();
  }
}
