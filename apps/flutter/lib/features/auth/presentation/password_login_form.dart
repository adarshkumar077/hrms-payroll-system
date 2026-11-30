import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../data/auth_controller.dart';
import 'auth_widgets.dart';

class PasswordLoginForm extends ConsumerStatefulWidget {
  const PasswordLoginForm({super.key});

  @override
  ConsumerState<PasswordLoginForm> createState() => _PasswordLoginFormState();
}

class _PasswordLoginFormState extends ConsumerState<PasswordLoginForm> {
  final _formKey = GlobalKey<FormState>();
  final _identifier = TextEditingController();
  final _password = TextEditingController();
  final _totp = TextEditingController();
  bool _show = false;
  bool _loading = false;
  bool _needsTotp = false;
  String? _error;

  @override
  void dispose() {
    _identifier.dispose();
    _password.dispose();
    _totp.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final session = await ref.read(authRepositoryProvider).login(
            identifier: _identifier.text.trim(),
            password: _password.text,
            totpCode: _totp.text.trim(),
          );
      await ref.read(authControllerProvider.notifier).acceptSession(session);
      // The router redirect takes over (home or forced password change).
    } catch (e) {
      final msg = errorMessage(e, 'Login failed');
      if (!mounted) return;
      setState(() {
        _error = msg;
        if (RegExp('2fa', caseSensitive: false).hasMatch(msg)) {
          _needsTotp = true;
        }
      });
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Form(
      key: _formKey,
      child: Card(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              LabeledField(
                label: 'User ID / Email Address',
                child: TextFormField(
                  controller: _identifier,
                  autofillHints: const [AutofillHints.username],
                  textInputAction: TextInputAction.next,
                  decoration: const InputDecoration(
                    hintText: 'admin@eitf.in',
                    helperText:
                        'Use your User ID, employee code, or email address.',
                  ),
                  validator: (v) =>
                      requiredMin(v, 3, label: 'User ID or email'),
                ),
              ),
              const SizedBox(height: 16),
              LabeledField(
                label: 'Password',
                child: TextFormField(
                  controller: _password,
                  obscureText: !_show,
                  autofillHints: const [AutofillHints.password],
                  textInputAction: TextInputAction.done,
                  onFieldSubmitted: (_) => _submit(),
                  decoration: InputDecoration(
                    suffixIcon: IconButton(
                      tooltip: _show ? 'Hide password' : 'Show password',
                      icon: Icon(_show
                          ? Icons.visibility_off_outlined
                          : Icons.visibility_outlined),
                      onPressed: () => setState(() => _show = !_show),
                    ),
                  ),
                  validator: (v) =>
                      (v == null || v.isEmpty) ? 'Password is required' : null,
                ),
              ),
              const SizedBox(height: 16),
              LabeledField(
                label: _needsTotp ? '2FA code (required)' : '2FA code (optional)',
                child: TextFormField(
                  controller: _totp,
                  keyboardType: TextInputType.number,
                  maxLength: 6,
                  decoration: const InputDecoration(counterText: ''),
                  validator: (v) => _needsTotp && (v == null || v.trim().isEmpty)
                      ? 'Enter your 6-digit 2FA code'
                      : null,
                ),
              ),
              if (_error != null) ...[
                const SizedBox(height: 12),
                ErrorBox(_error!),
              ],
              const SizedBox(height: 16),
              FilledButton(
                onPressed: _loading ? null : _submit,
                child: Text(_loading ? 'Signing in…' : 'Sign in'),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
