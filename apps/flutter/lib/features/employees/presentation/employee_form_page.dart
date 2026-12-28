import 'dart:math';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/widgets/async_body.dart';
import '../data/employee_validation.dart';
import '../data/employees_repository.dart';

const _personalKeys = <(String, String)>[
  ('nationality', 'Nationality'),
  ('religion', 'Religion'),
  ('fatherName', "Father's name"),
  ('motherName', "Mother's name"),
  ('spouseName', "Spouse's name"),
  ('addressLine1', 'Address line 1'),
  ('addressLine2', 'Address line 2'),
  ('city', 'City'),
  ('state', 'State'),
  ('country', 'Country'),
  ('pincode', 'Pincode'),
  ('permanentLine1', 'Permanent address line 1'),
  ('permanentLine2', 'Permanent address line 2'),
  ('permanentCity', 'Permanent city'),
  ('permanentState', 'Permanent state'),
  ('permanentCountry', 'Permanent country'),
  ('permanentPincode', 'Permanent pincode'),
];
const _employmentKeys = <(String, String)>[
  ('workLocation', 'Work location'),
  ('grade', 'Grade'),
  ('band', 'Band'),
  ('costCenter', 'Cost center'),
  ('shiftCode', 'Shift code'),
  ('noticePeriodDays', 'Notice period (days)'),
  ('notes', 'Notes'),
];
const _bankKeys = <(String, String)>[
  ('accountHolder', 'Account holder'),
  ('bankName', 'Bank name'),
  ('accountNumber', 'Account number'),
  ('ifsc', 'IFSC'),
  ('branch', 'Branch'),
  ('accountType', 'Account type'),
];
const _govKeys = <(String, String)>[
  ('aadhaarNumber', 'Aadhaar number'),
  ('panNumber', 'PAN number'),
  ('passportNumber', 'Passport number'),
  ('uan', 'UAN'),
  ('pfNumber', 'PF number'),
  ('esicNumber', 'ESIC number'),
];

String generatePassword([int length = 14]) {
  const chars =
      'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#%';
  final r = Random.secure();
  return List.generate(length, (_) => chars[r.nextInt(chars.length)]).join();
}

/// Create (employeeId == null) or edit form for an employee.
class EmployeeFormPage extends ConsumerStatefulWidget {
  const EmployeeFormPage({super.key, this.employeeId});
  final String? employeeId;

  @override
  ConsumerState<EmployeeFormPage> createState() => _EmployeeFormPageState();
}

class _EmployeeFormPageState extends ConsumerState<EmployeeFormPage> {
  final _formKey = GlobalKey<FormState>();
  final _c = <String, TextEditingController>{};
  String? _gender;
  String? _employmentType;
  bool _saving = false;
  bool _showPw = false;
  String? _error;
  final _serverErrors = <String, String>{};
  Json? _loaded;
  Object? _loadError;

  bool get _isEdit => widget.employeeId != null;

  TextEditingController c(String k) =>
      _c.putIfAbsent(k, () => TextEditingController());

  @override
  void initState() {
    super.initState();
    if (_isEdit) _load();
  }

  @override
  void dispose() {
    for (final t in _c.values) {
      t.dispose();
    }
    super.dispose();
  }

  Future<void> _load() async {
    try {
      final e = await ref.read(employeesRepoProvider).get(widget.employeeId!);
      if (!mounted) return;
      for (final k in [
        'employeeCode',
        'firstName',
        'middleName',
        'lastName',
        'email',
        'mobile',
        'workEmail',
        'personalEmail',
        'department',
        'designation',
      ]) {
        c(k).text = (e[k] ?? '') as String;
      }
      for (final (group, keys) in [
        ('personal', _personalKeys),
        ('employment', _employmentKeys),
        ('bank', _bankKeys),
        ('government', _govKeys),
      ]) {
        final m = e[group];
        for (final (k, _) in keys) {
          final v = m is Map ? m[k] : null;
          c('$group.$k').text = v == null ? '' : '$v';
        }
      }
      setState(() {
        _gender = e['gender'] as String?;
        final et = e['employment'];
        _employmentType = et is Map ? et['employmentType'] as String? : null;
        _loaded = e;
      });
    } catch (e) {
      if (mounted) setState(() => _loadError = e);
    }
  }

  String? _srv(String field, String? Function() local) =>
      _serverErrors[field] ?? local();

  Json _group(String group, List<(String, String)> keys,
      {Map<String, dynamic> extra = const {}}) {
    final out = <String, dynamic>{...extra};
    for (final (k, _) in keys) {
      final v = c('$group.$k').text.trim();
      if (v.isEmpty) continue;
      out[k] = k == 'noticePeriodDays' ? (int.tryParse(v) ?? 0) : v;
    }
    return out;
  }

  Json buildBody() {
    String? opt(String k) {
      final v = c(k).text.trim();
      return v.isEmpty ? null : v;
    }

    final body = <String, dynamic>{
      'employeeCode': c('employeeCode').text.trim(),
      'firstName': c('firstName').text.trim(),
      'lastName': opt('lastName'),
      'email': c('email').text.trim().toLowerCase(),
      'mobile': c('mobile').text,
      'gender': _gender,
      'department': opt('department'),
      'designation': opt('designation'),
    };
    if (_isEdit) {
      body['middleName'] = opt('middleName');
      body['workEmail'] = opt('workEmail');
      body['personalEmail'] = opt('personalEmail');
      final p = _group('personal', _personalKeys);
      final emp = _group('employment', _employmentKeys, extra: {
        'employmentType': ?_employmentType,
      });
      final b = _group('bank', _bankKeys);
      final g = _group('government', _govKeys);
      if (p.isNotEmpty) body['personal'] = p;
      if (emp.isNotEmpty) body['employment'] = emp;
      if (b.isNotEmpty) body['bank'] = b;
      if (g.isNotEmpty) body['government'] = g;
    } else {
      if (_employmentType != null) {
        body['employment'] = {'employmentType': _employmentType};
      }
      final u = opt('username');
      if (u != null) body['username'] = u;
      body['password'] = c('password').text;
      body['confirmPassword'] = c('confirmPassword').text;
      body['createLogin'] = true;
    }
    body.removeWhere((_, v) => v == null);
    return body;
  }

  Future<void> _submit() async {
    setState(() {
      _error = null;
      _serverErrors.clear();
    });
    if (!_formKey.currentState!.validate()) {
      setState(() => _error = 'Please fix the highlighted fields before saving.');
      return;
    }
    if (!_isEdit && c('password').text != c('confirmPassword').text) {
      setState(() => _error = 'Passwords do not match.');
      return;
    }
    final repo = ref.read(employeesRepoProvider);
    setState(() => _saving = true);
    try {
      final code = c('employeeCode').text.trim();
      if (!await repo.codeAvailable(code, excludeId: widget.employeeId)) {
        setState(() {
          _serverErrors['employeeCode'] = kEmployeeCodeExists;
          _error = kEmployeeCodeExists;
        });
        return;
      }
      final Json saved;
      if (_isEdit) {
        saved = await repo.update(widget.employeeId!, buildBody());
      } else {
        saved = await repo.create(buildBody());
      }
      ref.invalidate(employeesListProvider);
      final id = (saved['id'] ?? widget.employeeId) as String;
      ref.invalidate(employeeDetailProvider(id));
      if (!mounted) return;
      toast(context, _isEdit ? 'Employee saved successfully.' : 'Employee created.');
      context.go('/employees/$id');
    } on ApiError catch (e) {
      final f = fieldForServerError(e.message,
          hasUsername: c('username').text.trim().isNotEmpty);
      setState(() {
        _error = e.message;
        if (f != null) _serverErrors[f] = e.message;
      });
      _formKey.currentState?.validate();
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  Future<void> _autoCode() async {
    try {
      final code = await ref.read(employeesRepoProvider).nextCode();
      setState(() {
        c('employeeCode').text = code;
        _serverErrors.remove('employeeCode');
      });
    } catch (e) {
      setState(() => _error = errorMessage(e));
    }
  }

  Widget _field(String key, String label,
      {String? Function(String?)? validator,
      List<Widget>? suffix,
      bool obscure = false,
      TextInputType? type,
      void Function(String)? onChanged}) {
    return TextFormField(
      controller: c(key),
      obscureText: obscure,
      keyboardType: type,
      onChanged: (v) {
        if (_serverErrors.remove(key) != null) setState(() {});
        onChanged?.call(v);
      },
      decoration: InputDecoration(
        labelText: label,
        suffixIcon: suffix == null ? null : Row(
          mainAxisSize: MainAxisSize.min,
          children: suffix,
        ),
      ),
      validator: (v) => _srv(key, () => validator?.call(v)),
    );
  }

  Widget _grid(List<Widget> children) => LayoutBuilder(builder: (context, cs) {
        final cols = cs.maxWidth >= 700 ? 2 : 1;
        final w = (cs.maxWidth - (cols - 1) * 12) / cols;
        return Wrap(spacing: 12, runSpacing: 12, children: [
          for (final ch in children) SizedBox(width: w, child: ch),
        ]);
      });

  Widget _section(String title, List<Widget> children) => Card(
        margin: const EdgeInsets.only(bottom: 16),
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(title, style: Theme.of(context).textTheme.titleMedium),
            const SizedBox(height: 12),
            _grid(children),
          ]),
        ),
      );

  List<Widget> _keyFields(String group, List<(String, String)> keys) => [
        for (final (k, l) in keys)
          _field('$group.$k', l,
              type: k == 'noticePeriodDays' ? TextInputType.number : null),
      ];

  @override
  Widget build(BuildContext context) {
    if (_isEdit && _loadError != null) {
      return ErrorBanner(message: errorMessage(_loadError!), onRetry: () {
        setState(() => _loadError = null);
        _load();
      });
    }
    if (_isEdit && _loaded == null) {
      return const Center(child: CircularProgressIndicator());
    }
    return SingleChildScrollView(
      child: PageColumn(
        maxWidth: 900,
        child: Form(
          key: _formKey,
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              IconButton(
                  onPressed: () => context.go(_isEdit
                      ? '/employees/${widget.employeeId}'
                      : '/employees'),
                  icon: const Icon(Icons.arrow_back)),
              Text(_isEdit ? 'Edit employee' : 'Add employee',
                  style: Theme.of(context).textTheme.headlineSmall),
            ]),
            const SizedBox(height: 12),
            if (_error != null) InlineError(_error!),
            _section('Basics', [
              _field('employeeCode', 'Employee Code *',
                  validator: validateCode,
                  suffix: [
                    TextButton(onPressed: _autoCode, child: const Text('Auto')),
                  ]),
              _field('firstName', 'First name *', validator: validateFirstName),
              if (_isEdit) _field('middleName', 'Middle name'),
              _field('lastName', 'Last name'),
              _field('email', 'Email *',
                  validator: validateEmail, type: TextInputType.emailAddress),
              _field('mobile', 'Mobile *',
                  validator: validateMobile,
                  type: TextInputType.phone,
                  onChanged: (v) {
                    final s = sanitizeMobile(v);
                    if (s != v) {
                      c('mobile').value = TextEditingValue(
                        text: s,
                        selection: TextSelection.collapsed(offset: s.length),
                      );
                    }
                  }),
              DropdownButtonFormField<String>(
                key: ValueKey('gender-$_gender'),
                initialValue: _gender,
                decoration: const InputDecoration(labelText: 'Gender *'),
                items: [
                  for (final g in kGenders)
                    DropdownMenuItem(value: g, child: Text(g)),
                ],
                onChanged: (v) => setState(() => _gender = v),
                validator: validateGender,
              ),
              DropdownButtonFormField<String>(
                key: ValueKey('etype-$_employmentType'),
                initialValue: _employmentType,
                decoration: const InputDecoration(labelText: 'Employment type'),
                items: [
                  for (final g in kEmploymentTypes)
                    DropdownMenuItem(value: g, child: Text(g)),
                ],
                onChanged: (v) => setState(() => _employmentType = v),
              ),
              _field('department', 'Department'),
              _field('designation', 'Designation'),
              if (_isEdit) _field('workEmail', 'Work email'),
              if (_isEdit) _field('personalEmail', 'Personal email'),
            ]),
            if (!_isEdit)
              _section('Login account', [
                _field('username', 'Username (optional, min 5 chars)',
                    validator: validateUsername),
                const SizedBox.shrink(),
                _field('password', 'Password *',
                    obscure: !_showPw,
                    validator: validatePassword,
                    suffix: [
                      IconButton(
                        tooltip: 'Generate',
                        icon: const Icon(Icons.auto_fix_high, size: 20),
                        onPressed: () => setState(() {
                          final p = generatePassword();
                          c('password').text = p;
                          c('confirmPassword').text = p;
                          _showPw = true;
                        }),
                      ),
                      IconButton(
                        tooltip: _showPw ? 'Hide' : 'Show',
                        icon: Icon(
                            _showPw ? Icons.visibility_off : Icons.visibility,
                            size: 20),
                        onPressed: () => setState(() => _showPw = !_showPw),
                      ),
                    ]),
                _field('confirmPassword', 'Confirm password *',
                    obscure: !_showPw,
                    validator: (v) => v != c('password').text
                        ? 'Passwords do not match.'
                        : null),
              ]),
            if (_isEdit) ...[
              _section('Personal', _keyFields('personal', _personalKeys)),
              _section('Employment', _keyFields('employment', _employmentKeys)),
              _section('Bank', _keyFields('bank', _bankKeys)),
              _section('Government IDs', _keyFields('government', _govKeys)),
            ],
            Row(children: [
              FilledButton(
                onPressed: _saving ? null : _submit,
                child: Text(_saving
                    ? 'Saving…'
                    : _isEdit
                        ? 'Save changes'
                        : 'Create employee'),
              ),
              const SizedBox(width: 12),
              TextButton(
                onPressed: () => context.go(_isEdit
                    ? '/employees/${widget.employeeId}'
                    : '/employees'),
                child: const Text('Cancel'),
              ),
            ]),
            const SizedBox(height: 32),
          ]),
        ),
      ),
    );
  }
}
