import 'package:eitf_hrms/core/api/api_client.dart';
import 'package:eitf_hrms/core/api/session.dart';
import 'package:eitf_hrms/core/api/token_store.dart';
import 'package:eitf_hrms/features/auth/data/auth_controller.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import 'api_client_test.dart' show FakeAdapter;

class FakeAuth extends AuthController {
  FakeAuth(this.roles);
  final List<String> roles;

  @override
  AuthState build() => AuthState(
        status: AuthStatus.authenticated,
        user: SessionUser(
            id: 'u1', companyId: 'c1', displayName: 'T', roles: roles),
      );
}

ApiClient fakeClient(FakeAdapter a, Ref ref) => ApiClient.create(
      tokens: ref.watch(tokenStoreProvider),
      adapter: a,
      baseUrl: 'http://x/api/v1',
      isWeb: false,
    );

Widget peopleHost(FakeAdapter adapter, Widget child,
        {List<String> roles = const ['HR']}) =>
    ProviderScope(
      overrides: [
        tokenStoreProvider.overrideWithValue(MemoryTokenStore()),
        authControllerProvider.overrideWith(() => FakeAuth(roles)),
        apiClientProvider.overrideWith((ref) => fakeClient(adapter, ref)),
      ],
      child: MaterialApp(home: Scaffold(body: child)),
    );
