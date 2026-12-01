import 'package:eitf_hrms/core/api/api_client.dart';
import 'package:eitf_hrms/core/api/token_store.dart';
import 'package:eitf_hrms/features/auth/data/auth_controller.dart';
import 'package:eitf_hrms/features/auth/presentation/password_login_form.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

import 'api_client_test.dart' show FakeAdapter;

Widget host(FakeAdapter adapter) => ProviderScope(
      overrides: [
        tokenStoreProvider.overrideWithValue(MemoryTokenStore()),
        apiClientProvider.overrideWith((ref) => ApiClient.create(
              tokens: ref.watch(tokenStoreProvider),
              adapter: adapter,
              baseUrl: 'http://x/api/v1',
              isWeb: false,
            )),
      ],
      child: const MaterialApp(
        home: Scaffold(body: SingleChildScrollView(child: PasswordLoginForm())),
      ),
    );

void main() {
  testWidgets('empty form shows validation errors and sends nothing',
      (tester) async {
    final adapter = FakeAdapter((o) async => (200, {}));
    await tester.pumpWidget(host(adapter));

    await tester.tap(find.text('Sign in'));
    await tester.pump();

    expect(find.text('User ID or email is required'), findsOneWidget);
    expect(find.text('Password is required'), findsOneWidget);
    expect(adapter.requests, isEmpty);
  });

  testWidgets('identifier shorter than 3 characters is rejected',
      (tester) async {
    final adapter = FakeAdapter((o) async => (200, {}));
    await tester.pumpWidget(host(adapter));

    await tester.enterText(find.byType(TextFormField).at(0), 'ab');
    await tester.enterText(find.byType(TextFormField).at(1), 'secret');
    await tester.tap(find.text('Sign in'));
    await tester.pump();

    expect(find.textContaining('at least 3 characters'), findsOneWidget);
    expect(adapter.requests, isEmpty);
  });

  testWidgets('server error message is displayed', (tester) async {
    final adapter = FakeAdapter((o) async => (
          401,
          {'statusCode': 401, 'message': 'Invalid User ID/Email or Password.'}
        ));
    await tester.pumpWidget(host(adapter));

    await tester.enterText(find.byType(TextFormField).at(0), 'EITF001');
    await tester.enterText(find.byType(TextFormField).at(1), 'wrong');
    await tester.tap(find.text('Sign in'));
    await tester.pumpAndSettle();

    expect(find.text('Invalid User ID/Email or Password.'), findsOneWidget);
    expect(adapter.requests.single.path, '/auth/login');
  });
}
