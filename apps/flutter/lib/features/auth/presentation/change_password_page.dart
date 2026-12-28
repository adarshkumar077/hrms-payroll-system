import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/theme/app_theme.dart';
import '../data/auth_controller.dart';
import 'auth_widgets.dart';

/// Forced password change (`forcePasswordChange` from login/setup).
class ChangePasswordPage extends ConsumerStatefulWidget {
  const ChangePasswordPage({super.key});

  @override
  ConsumerState<ChangePasswordPage> createState() =>
      _ChangePasswordPageState();
}

class _ChangePasswordPageState extends ConsumerState<ChangePasswordPage> {
  final _formKey = GlobalKey<FormState>();
  final _current = TextEditingController();
  final _new = TextEditingController();
  final _confirm = TextEditingController();
  bool _loading = false;
  String? _error;

  @override
  void dispose() {
    _current.dispose();
    _new.dispose();
    _confirm.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      await ref.read(authRepositoryProvider).changePassword(
            currentPassword: _current.text,
            newPassword: _new.text,
            confirmPassword: _confirm.text,
          );
      // Reload the user so forcePasswordChange clears; the router then
      // redirects to the dashboard.
      await ref.read(authControllerProvider.notifier).reloadUser();
    } catch (e) {
      if (mounted) {
        setState(() => _error = errorMessage(e, 'Could not change password'));
      }
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: Center(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(24),
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 440),
            child: Form(
              key: _formKey,
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text('Change your password',
                      style: Theme.of(context).textTheme.headlineMedium),
                  const SizedBox(height: 8),
                  const Text(
                    'You must set a new password before continuing.',
                    style: TextStyle(color: Brand.ink500),
                  ),
                  const SizedBox(height: 24),
                  Card(
                    child: Padding(
                      padding: const EdgeInsets.all(24),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          LabeledField(
                            label: 'Current password',
                            child: TextFormField(
                              controller: _current,
                              obscureText: true,
                              validator: (v) => (v ?? '').isEmpty
                                  ? 'Current password is required'
                                  : null,
                            ),
                          ),
                          const SizedBox(height: 16),
                          LabeledField(
                            label: 'New password',
                            child: TextFormField(
                              controller: _new,
                              obscureText: true,
                              validator: (v) {
                                final e =
                                    requiredMin(v, 8, label: 'New password');
                                if (e != null) return e;
                                if (v == _current.text) {
                                  return 'Must differ from the current password';
                                }
                                return null;
                              },
                            ),
                          ),
                          const SizedBox(height: 16),
                          LabeledField(
                            label: 'Confirm new password',
                            child: TextFormField(
                              controller: _confirm,
                              obscureText: true,
                              onFieldSubmitted: (_) => _submit(),
                              validator: (v) => v != _new.text
                                  ? 'Passwords do not match.'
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
                            child: Text(
                                _loading ? 'Updating…' : 'Update password'),
                          ),
                        ],
                      ),
                    ),
                  ),
                  const SizedBox(height: 12),
                  TextButton(
                    onPressed: () =>
                        ref.read(authControllerProvider.notifier).logout(),
                    child: const Text('Sign out'),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}
