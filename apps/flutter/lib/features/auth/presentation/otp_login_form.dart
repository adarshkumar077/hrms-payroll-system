import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../data/auth_controller.dart';
import '../data/auth_repository.dart';
import 'auth_widgets.dart';

final otpStatusProvider = FutureProvider.autoDispose<OtpStatus>(
    (ref) => ref.watch(authRepositoryProvider).otpStatus());

String _mmss(int s) => '${s ~/ 60}:${(s % 60).toString().padLeft(2, '0')}';

class OtpLoginForm extends ConsumerStatefulWidget {
  const OtpLoginForm({super.key});

  @override
  ConsumerState<OtpLoginForm> createState() => _OtpLoginFormState();
}

class _OtpLoginFormState extends ConsumerState<OtpLoginForm> {
  final _formKey = GlobalKey<FormState>();
  final _mobile = TextEditingController();
  final _code = TextEditingController();
  final _totp = TextEditingController();

  Timer? _timer;
  bool _sent = false;
  bool _loading = false;
  bool _disabledByServer = false;
  String? _serverConfigError;
  String? _info;
  String? _error;
  int _resendIn = 0;
  int _expiresIn = 0;

  @override
  void dispose() {
    _timer?.cancel();
    _mobile.dispose();
    _code.dispose();
    _totp.dispose();
    super.dispose();
  }

  void _startClock() {
    _timer?.cancel();
    _timer = Timer.periodic(const Duration(seconds: 1), (_) {
      if (!mounted) return;
      setState(() {
        if (_resendIn > 0) _resendIn--;
        if (_expiresIn > 0) _expiresIn--;
      });
      if (_resendIn == 0 && _expiresIn == 0) _timer?.cancel();
    });
  }

  String get _maskedMobile {
    final d = _mobile.text.replaceAll(RegExp(r'\D'), '');
    if (d.length < 10) return '';
    return '+91 ******${d.substring(d.length - 4)}';
  }

  bool get _expired => _sent && _expiresIn <= 0;

  Future<void> _request() async {
    if (_resendIn > 0 || _loading) return;
    if (!_formKey.currentState!.validate()) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final res = await ref
          .read(authRepositoryProvider)
          .requestOtp(_mobile.text.trim());
      if (!mounted) return;
      setState(() {
        _code.clear();
        _info = res.message;
        _resendIn = res.resendAfterSeconds;
        _expiresIn = res.expiresInSeconds;
        _sent = true;
      });
      _startClock();
    } catch (e) {
      if (!mounted) return;
      final msg = errorMessage(e, 'OTP request failed');
      final wait = RegExp(r'wait (\d+) seconds', caseSensitive: false)
          .firstMatch(msg);
      setState(() {
        if (wait != null) {
          _resendIn = int.parse(wait.group(1)!);
          _startClock();
        }
        if (e is ApiError && e.statusCode == 503) {
          // Server cannot deliver OTPs: never show "OTP sent".
          _disabledByServer = true;
          _serverConfigError = msg;
        } else {
          _error = msg;
        }
      });
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _verify() async {
    if (!_formKey.currentState!.validate()) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final session = await ref.read(authRepositoryProvider).verifyOtp(
            mobile: _mobile.text.trim(),
            code: _code.text.trim(),
            totpCode: _totp.text.trim(),
          );
      await ref.read(authControllerProvider.notifier).acceptSession(session);
    } catch (e) {
      final msg = errorMessage(e, 'OTP verification failed');
      if (!mounted) return;
      setState(() {
        _error = msg;
        // Expired / used up: this code can no longer be used.
        if (RegExp('expired|request a new OTP', caseSensitive: false)
            .hasMatch(msg)) {
          _expiresIn = 0;
        }
      });
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  void _changeNumber() => setState(() {
        _sent = false;
        _code.clear();
        _info = null;
        _expiresIn = 0;
        _error = null;
      });

  @override
  Widget build(BuildContext context) {
    final status = ref.watch(otpStatusProvider);
    final enabled = status.maybeWhen(
          data: (s) => s.enabled,
          orElse: () => false,
        ) &&
        !_disabledByServer;
    final isSms = status.maybeWhen(data: (s) => s.isSms, orElse: () => false);
    final configError = _serverConfigError ??
        status.maybeWhen(
          data: (s) => s.enabled
              ? null
              : (s.configurationError ??
                  'Mobile OTP login is not configured on this server.'),
          error: (_, _) =>
              'Could not reach the server to check Mobile OTP login. Please try again later.',
          orElse: () => null,
        );

    final canSubmit = !_loading &&
        enabled &&
        (_sent ? (!_expired && _code.text.length == 6) : _resendIn == 0);

    return Form(
      key: _formKey,
      child: Card(
        child: Padding(
          padding: const EdgeInsets.all(20),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                '${isSms ? 'For employees: enter your registered mobile number and we will send a one-time code to it by SMS.' : 'For employees: enter your registered mobile number and we will email a one-time code to the email address registered with HR.'} '
                'Admin and HR users sign in with User ID and password.',
                style: const TextStyle(fontSize: 12, color: Color(0xFF64748B)),
              ),
              if (status.isLoading) ...[
                const SizedBox(height: 12),
                const LinearProgressIndicator(),
              ],
              if (!enabled && configError != null) ...[
                const SizedBox(height: 12),
                ErrorBox('OTP delivery not configured. $configError'),
              ],
              const SizedBox(height: 16),
              LabeledField(
                label: 'Mobile number',
                child: TextFormField(
                  controller: _mobile,
                  enabled: !_sent,
                  keyboardType: TextInputType.phone,
                  autofillHints: const [AutofillHints.telephoneNumber],
                  maxLength: 15,
                  inputFormatters: [
                    FilteringTextInputFormatter.allow(RegExp(r'[\d+\s-]')),
                  ],
                  decoration: const InputDecoration(
                    hintText: '10-digit mobile number',
                    counterText: '',
                  ),
                  validator: (v) {
                    final d = (v ?? '').replaceAll(RegExp(r'\D'), '');
                    if (d.isEmpty) return 'Mobile number is required';
                    if (d.length < 10) return 'Enter a 10-digit mobile number';
                    return null;
                  },
                ),
              ),
              if (_sent) ...[
                const SizedBox(height: 16),
                if (!_expired)
                  InfoBox(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          isSms
                              ? 'OTP sent by SMS${_maskedMobile.isEmpty ? '' : ' to $_maskedMobile'}'
                              : 'OTP sent by email${_maskedMobile.isEmpty ? '' : ' (mobile $_maskedMobile)'}',
                          style: const TextStyle(fontWeight: FontWeight.w600),
                        ),
                        const SizedBox(height: 2),
                        Text('${_info ?? ''} It expires in ${_mmss(_expiresIn)}.'),
                      ],
                    ),
                  )
                else if (_error == null)
                  const InfoBox(
                    warning: true,
                    child: Text(
                        'This OTP has expired. Please request a new OTP.'),
                  ),
                const SizedBox(height: 16),
                LabeledField(
                  label: 'OTP code',
                  child: TextFormField(
                    controller: _code,
                    keyboardType: TextInputType.number,
                    autofillHints: const [AutofillHints.oneTimeCode],
                    maxLength: 6,
                    onChanged: (_) => setState(() {}),
                    onFieldSubmitted: (_) => canSubmit ? _verify() : null,
                    inputFormatters: [FilteringTextInputFormatter.digitsOnly],
                    decoration: const InputDecoration(
                        hintText: '6-digit OTP', counterText: ''),
                    validator: (v) => (v ?? '').length == 6
                        ? null
                        : 'Enter the 6-digit code',
                  ),
                ),
                const SizedBox(height: 4),
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    TextButton(
                        onPressed: _changeNumber,
                        child: const Text('Change number')),
                    TextButton(
                      onPressed: (_resendIn > 0 || _loading) ? null : _request,
                      child: Text(_resendIn > 0
                          ? 'Resend OTP in ${_resendIn}s'
                          : 'Resend OTP'),
                    ),
                  ],
                ),
                LabeledField(
                  label: '2FA code (optional)',
                  child: TextFormField(
                    controller: _totp,
                    keyboardType: TextInputType.number,
                    maxLength: 6,
                    decoration: const InputDecoration(counterText: ''),
                  ),
                ),
              ],
              if (_error != null) ...[
                const SizedBox(height: 12),
                ErrorBox(_error!),
              ],
              const SizedBox(height: 16),
              FilledButton(
                onPressed: canSubmit ? (_sent ? _verify : _request) : null,
                child: Text(_loading
                    ? 'Please wait…'
                    : _sent
                        ? 'Verify OTP'
                        : _resendIn > 0
                            ? 'Send OTP in ${_resendIn}s'
                            : 'Send OTP'),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
