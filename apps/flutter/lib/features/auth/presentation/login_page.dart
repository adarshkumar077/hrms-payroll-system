import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_theme.dart';
import '../data/auth_controller.dart';
import '../data/auth_repository.dart';
import 'otp_login_form.dart';
import 'password_login_form.dart';
import 'setup_form.dart';

final setupStatusProvider = FutureProvider.autoDispose<SetupStatus>(
    (ref) => ref.watch(authRepositoryProvider).setupStatus());

enum _Mode { password, otp }

class LoginPage extends ConsumerStatefulWidget {
  const LoginPage({super.key});

  @override
  ConsumerState<LoginPage> createState() => _LoginPageState();
}

class _LoginPageState extends ConsumerState<LoginPage> {
  _Mode _mode = _Mode.password;

  @override
  Widget build(BuildContext context) {
    final wide = MediaQuery.sizeOf(context).width >= 1024;
    // Show the login form immediately; switch to setup only if the server
    // says no Super Admin exists yet. Errors fall back to the login form.
    final needsSetup = ref.watch(setupStatusProvider).maybeWhen(
          data: (s) => s.showSetup,
          orElse: () => false,
        );
    final theme = Theme.of(context);

    final form = Center(
      child: SingleChildScrollView(
        padding: const EdgeInsets.all(24),
        child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 440),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (!wide) ...[
                const _Logo(dark: false),
                const SizedBox(height: 32),
              ],
              Text(needsSetup ? 'Initial Super Admin Setup' : 'Welcome back',
                  style: theme.textTheme.headlineMedium),
              const SizedBox(height: 8),
              Text(
                needsSetup
                    ? 'Create the first Super Admin account. No default credentials exist.'
                    : 'Sign in to access your workspace',
                style: const TextStyle(fontSize: 14, color: Brand.ink500),
              ),
              const SizedBox(height: 28),
              if (needsSetup)
                const SetupForm()
              else ...[
                _Tabs(
                  mode: _mode,
                  onChanged: (m) => setState(() => _mode = m),
                ),
                const SizedBox(height: 20),
                if (_mode == _Mode.password)
                  const PasswordLoginForm()
                else
                  const OtpLoginForm(),
              ],
            ],
          ),
        ),
      ),
    );

    return Scaffold(
      body: wide
          ? Row(
              children: [
                const Expanded(flex: 11, child: _BrandPanel()),
                Expanded(flex: 9, child: form),
              ],
            )
          : SafeArea(child: form),
    );
  }
}

class _Tabs extends StatelessWidget {
  const _Tabs({required this.mode, required this.onChanged});

  final _Mode mode;
  final ValueChanged<_Mode> onChanged;

  @override
  Widget build(BuildContext context) {
    Widget tab(_Mode m, String label) {
      final selected = mode == m;
      return Expanded(
        child: GestureDetector(
          behavior: HitTestBehavior.opaque,
          onTap: () => onChanged(m),
          child: AnimatedContainer(
            duration: const Duration(milliseconds: 200),
            padding: const EdgeInsets.symmetric(vertical: 10),
            alignment: Alignment.center,
            decoration: BoxDecoration(
              color: selected ? Colors.white : Colors.transparent,
              borderRadius: BorderRadius.circular(10),
              boxShadow: selected
                  ? const [
                      BoxShadow(
                          color: Color(0x0A000000),
                          blurRadius: 3,
                          offset: Offset(0, 1))
                    ]
                  : null,
            ),
            child: Text(
              label,
              style: TextStyle(
                fontSize: 13,
                fontWeight: FontWeight.w600,
                color: selected ? Brand.brand700 : Brand.ink500,
              ),
            ),
          ),
        ),
      );
    }

    return Container(
      padding: const EdgeInsets.all(4),
      decoration: BoxDecoration(
        color: Brand.ink100.withValues(alpha: 0.9),
        borderRadius: BorderRadius.circular(12),
      ),
      child: Row(children: [
        tab(_Mode.password, 'Password Login'),
        tab(_Mode.otp, 'Mobile OTP Login'),
      ]),
    );
  }
}

class _Logo extends StatelessWidget {
  const _Logo({required this.dark});

  final bool dark;

  @override
  Widget build(BuildContext context) {
    final fg = dark ? Colors.white : Brand.ink900;
    return Row(
      children: [
        Container(
          width: 44,
          height: 44,
          decoration: BoxDecoration(
            color: dark ? Colors.white24 : Brand.brand600,
            borderRadius: BorderRadius.circular(14),
          ),
          alignment: Alignment.center,
          child: const Text('E',
              style: TextStyle(
                  color: Colors.white,
                  fontSize: 22,
                  fontWeight: FontWeight.w800)),
        ),
        const SizedBox(width: 12),
        Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text('EITF',
                style: TextStyle(
                    color: fg, fontSize: 20, fontWeight: FontWeight.w800)),
            Text('Enhancing IT Infrastructure',
                style: TextStyle(
                    color: dark ? Colors.white70 : Brand.ink400,
                    fontSize: 12)),
            Text('BkInfotech',
                style: TextStyle(
                    color: dark ? Colors.white54 : Brand.ink400,
                    fontSize: 10)),
          ],
        ),
      ],
    );
  }
}

class _BrandPanel extends StatelessWidget {
  const _BrandPanel();

  @override
  Widget build(BuildContext context) => Container(
        decoration: const BoxDecoration(gradient: Brand.gradientBanner),
        padding: const EdgeInsets.all(56),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisAlignment: MainAxisAlignment.spaceBetween,
          children: [
            Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const _Logo(dark: true),
                const SizedBox(height: 64),
                Text(
                  'Enterprise Human\nResources Management',
                  style: Theme.of(context).textTheme.headlineLarge?.copyWith(
                        color: Colors.white,
                        fontSize: 42,
                        height: 1.15,
                      ),
                ),
                const SizedBox(height: 24),
                ConstrainedBox(
                  constraints: BoxConstraints(maxWidth: 420),
                  child: Text(
                    'Streamline your workforce operations with a premium, '
                    'all-in-one platform for people, payroll, and performance.',
                    style: TextStyle(
                        color: Colors.white70, fontSize: 17, height: 1.5),
                  ),
                ),
              ],
            ),
            Row(
              children: [
                for (final s in const [
                  ('99.9%', 'Uptime'),
                  ('50+', 'Modules'),
                  ('24/7', 'Support'),
                ])
                  Expanded(
                    child: Container(
                      margin: const EdgeInsets.only(right: 16),
                      padding: const EdgeInsets.all(16),
                      decoration: BoxDecoration(
                        color: Brand.brand900.withValues(alpha: 0.5),
                        borderRadius: BorderRadius.circular(16),
                      ),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(s.$1,
                              style: const TextStyle(
                                  color: Colors.white,
                                  fontSize: 24,
                                  fontWeight: FontWeight.w700)),
                          const SizedBox(height: 4),
                          Text(s.$2,
                              style: const TextStyle(
                                  color: Colors.white60, fontSize: 13)),
                        ],
                      ),
                    ),
                  ),
              ],
            ),
          ],
        ),
      );
}
