import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../data/auth_controller.dart';
import 'auth_widgets.dart';

/// First-run Super Admin setup (shown when /auth/setup/status says so).
class SetupForm extends ConsumerStatefulWidget {
  const SetupForm({super.key});

  @override
  ConsumerState<SetupForm> createState() => _SetupFormState();
}

class _SetupFormState extends ConsumerState<SetupForm> {
  final _formKey = GlobalKey<FormState>();
  final _email = TextEditingController();
  final _mobile = TextEditingController();
  final _name = TextEditingController(text: 'Super Admin');
  final _password = TextEditingController();
  final _confirm = TextEditingController();
  bool _loading = false;
  String? _error;

  @override
  void dispose() {
    for (final c in [_email, _mobile, _name, _password, _confirm]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final session = await ref.read(authRepositoryProvider).setupSuperAdmin(
            email: _email.text.trim(),
            mobile: _mobile.text.trim(),
            displayName: _name.text.trim(),
            password: _password.text,
            confirmPassword: _confirm.text,
          );
      await ref.read(authControllerProvider.notifier).acceptSession(session);
    } catch (e) {
      if (mounted) setState(() => _error = errorMessage(e, 'Setup failed'));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) => Form(
        key: _formKey,
        child: Card(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                LabeledField(
                  label: 'Email Address',
                  child: TextFormField(
                    controller: _email,
                    keyboardType: TextInputType.emailAddress,
                    decoration: const InputDecoration(
                        hintText: 'Enter your email address'),
                    validator: (v) => requiredMin(v, 5, label: 'Email'),
                  ),
                ),
                const SizedBox(height: 16),
                LabeledField(
                  label: 'Mobile number',
                  child: TextFormField(
                    controller: _mobile,
                    keyboardType: TextInputType.phone,
                    maxLength: 15,
                    decoration: const InputDecoration(counterText: ''),
                    validator: (v) => requiredMin(v, 10, label: 'Mobile number'),
                  ),
                ),
                const SizedBox(height: 16),
                LabeledField(
                  label: 'Display name',
                  child: TextFormField(
                    controller: _name,
                    validator: (v) =>
                        (v ?? '').trim().isEmpty ? 'Name is required' : null,
                  ),
                ),
                const SizedBox(height: 16),
                LabeledField(
                  label: 'Password',
                  child: TextFormField(
                    controller: _password,
                    obscureText: true,
                    validator: (v) => requiredMin(v, 8, label: 'Password'),
                  ),
                ),
                const SizedBox(height: 16),
                LabeledField(
                  label: 'Confirm password',
                  child: TextFormField(
                    controller: _confirm,
                    obscureText: true,
                    validator: (v) => v != _password.text
                        ? 'Passwords do not match.'
                        : requiredMin(v, 8, label: 'Password'),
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
                      _loading ? 'Creating account…' : 'Create Super Admin'),
                ),
              ],
            ),
          ),
        ),
      );
}
