import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/async_body.dart';
import '../data/employees_repository.dart';
import 'employee_form_page.dart' show generatePassword;
import 'employee_salary_tab.dart';
import 'employees_page.dart';

String fmtDate(Object? v) {
  final s = dateOnly(v);
  if (s == null || s.isEmpty) return '—';
  final d = DateTime.tryParse(s);
  return d == null ? s : DateFormat('dd MMM yyyy').format(d);
}

class EmployeeDetailPage extends ConsumerStatefulWidget {
  const EmployeeDetailPage({super.key, required this.employeeId});
  final String employeeId;

  @override
  ConsumerState<EmployeeDetailPage> createState() => _EmployeeDetailPageState();
}

class _EmployeeDetailPageState extends ConsumerState<EmployeeDetailPage> {
  @override
  Widget build(BuildContext context) {
    final detail = ref.watch(employeeDetailProvider(widget.employeeId));
    final manage = canManageEmployees(ref);
    return AsyncBody<Json>(
      value: detail,
      onRetry: () => ref.invalidate(employeeDetailProvider(widget.employeeId)),
      data: (e) {
        final tabs = <(String, Widget)>[
          ('Profile', _Profile(e)),
          ('Job', _Job(e)),
          ('Bank & IDs', _Statutory(e)),
          ('Salary', EmployeeSalaryTab(employeeId: widget.employeeId, canEdit: manage)),
          ('Payroll history', PayrollHistoryTab(employeeId: widget.employeeId)),
          ('Status', _StatusTab(e, manage)),
          if (manage) ('Login', _LoginTab(widget.employeeId)),
        ];
        final name =
            '${e['firstName'] ?? ''} ${e['lastName'] ?? ''}'.trim();
        return DefaultTabController(
          length: tabs.length,
          child: PageColumn(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Row(children: [
                IconButton(
                    onPressed: () => context.go('/employees'),
                    icon: const Icon(Icons.arrow_back)),
                Expanded(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text(name, style: Theme.of(context).textTheme.headlineSmall),
                    Row(children: [
                      Text('${e['employeeCode'] ?? ''}',
                          style: const TextStyle(color: Brand.ink500)),
                      const SizedBox(width: 8),
                      StatusChip('${e['status'] ?? ''}',
                          active: e['isActive'] != false),
                    ]),
                  ]),
                ),
                if (manage)
                  OutlinedButton.icon(
                    onPressed: () =>
                        context.go('/employees/${widget.employeeId}/edit'),
                    icon: const Icon(Icons.edit_outlined),
                    label: const Text('Edit'),
                  ),
              ]),
              TabBar(
                isScrollable: true,
                tabAlignment: TabAlignment.start,
                tabs: [for (final t in tabs) Tab(text: t.$1)],
              ),
              Expanded(
                child: TabBarView(children: [
                  for (final t in tabs)
                    SingleChildScrollView(
                      padding: const EdgeInsets.only(top: 16, bottom: 32),
                      child: t.$2,
                    ),
                ]),
              ),
            ]),
          ),
        );
      },
    );
  }
}

/// Label / value rows in a card.
class KeyValueCard extends StatelessWidget {
  const KeyValueCard(this.title, this.rows, {super.key});
  final String title;
  final List<(String, Object?)> rows;

  @override
  Widget build(BuildContext context) => Card(
        margin: const EdgeInsets.only(bottom: 16),
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(title, style: Theme.of(context).textTheme.titleMedium),
            const SizedBox(height: 8),
            for (final (k, v) in rows)
              Padding(
                padding: const EdgeInsets.symmetric(vertical: 4),
                child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  SizedBox(
                      width: 150,
                      child: Text(k, style: const TextStyle(color: Brand.ink500))),
                  Expanded(
                      child: Text(
                          (v == null || '$v'.isEmpty) ? '—' : '$v')),
                ]),
              ),
          ]),
        ),
      );
}

Map get _empty => const {};
Map _m(Object? v) => v is Map ? v : _empty;

class _Profile extends StatelessWidget {
  const _Profile(this.e);
  final Json e;

  @override
  Widget build(BuildContext context) {
    final p = _m(e['personal']);
    final family = (e['familyMembers'] as List?) ?? const [];
    final emergency = (e['emergencyContacts'] as List?) ?? const [];
    return Column(children: [
      KeyValueCard('Contact', [
        ('Email', e['email']),
        ('Mobile', e['mobile']),
        ('Work email', e['workEmail']),
        ('Personal email', e['personalEmail']),
      ]),
      KeyValueCard('Personal', [
        ('Gender', e['gender']),
        ('Date of birth', fmtDate(e['dateOfBirth'])),
        ('Marital status', e['maritalStatus']),
        ('Blood group', e['bloodGroup']),
        ('Nationality', p['nationality']),
        ('Father', p['fatherName']),
        ('Mother', p['motherName']),
        ('Spouse', p['spouseName']),
        ('Address', [
          p['addressLine1'], p['addressLine2'], p['city'], p['state'], p['pincode']
        ].where((x) => x != null && '$x'.isNotEmpty).join(', ')),
      ]),
      if (family.isNotEmpty)
        KeyValueCard('Family', [
          for (final f in family) ('${f['relation']}', f['name']),
        ]),
      if (emergency.isNotEmpty)
        KeyValueCard('Emergency contacts', [
          for (final c in emergency)
            ('${c['name']}${c['relation'] != null ? ' (${c['relation']})' : ''}',
                c['phone']),
        ]),
    ]);
  }
}

class _Job extends StatelessWidget {
  const _Job(this.e);
  final Json e;

  @override
  Widget build(BuildContext context) {
    final j = _m(e['employment']);
    final rt = _m(e['reportingTo']);
    return Column(children: [
      KeyValueCard('Position', [
        ('Department', e['department']),
        ('Designation', e['designation']),
        ('Employment type', j['employmentType']),
        ('Work location', j['workLocation']),
        ('Grade / Band', [j['grade'], j['band']].where((x) => x != null).join(' / ')),
        ('Cost center', j['costCenter']),
        ('Shift code', j['shiftCode']),
        ('Reporting to',
            rt.isEmpty ? null : '${rt['firstName']} ${rt['lastName'] ?? ''} (${rt['employeeCode']})'),
      ]),
      KeyValueCard('Dates', [
        ('Joined', fmtDate(e['joinedAt'])),
        ('Probation ends', fmtDate(e['probationEndAt'])),
        ('Confirmed', fmtDate(e['confirmationAt'])),
        ('Exit', fmtDate(e['exitAt'])),
        ('Notice period (days)', j['noticePeriodDays']),
        ('Contract ends', fmtDate(j['contractEndAt'])),
      ]),
    ]);
  }
}

class _Statutory extends StatelessWidget {
  const _Statutory(this.e);
  final Json e;

  @override
  Widget build(BuildContext context) {
    final b = _m(e['bank']);
    final g = _m(e['government']);
    return Column(children: [
      KeyValueCard('Bank', [
        ('Account holder', b['accountHolder']),
        ('Bank', b['bankName']),
        ('Account number', b['accountNumber']),
        ('IFSC', b['ifsc']),
        ('Branch', b['branch']),
        ('Account type', b['accountType']),
      ]),
      KeyValueCard('Government IDs', [
        ('Aadhaar', g['aadhaarNumber']),
        ('PAN', g['panNumber']),
        ('Passport', g['passportNumber']),
        ('UAN', g['uan']),
        ('PF number', g['pfNumber']),
        ('ESIC number', g['esicNumber']),
      ]),
      KeyValueCard('Tax', [
        ('Tax regime', e['taxRegime']),
        ('PT state', e['ptState']),
      ]),
    ]);
  }
}

class _StatusTab extends ConsumerStatefulWidget {
  const _StatusTab(this.e, this.manage);
  final Json e;
  final bool manage;

  @override
  ConsumerState<_StatusTab> createState() => _StatusTabState();
}

class _StatusTabState extends ConsumerState<_StatusTab> {
  String? _status;
  final _reason = TextEditingController();
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  Future<void> _apply() async {
    final s = _status;
    if (s == null) return;
    final exit = const ['INACTIVE', 'TERMINATED', 'RESIGNED'].contains(s);
    if (exit) {
      final ok = await confirmDialog(context, 'Change status',
          'Set status to $s? The employee may lose access.',
          action: 'Change', danger: true);
      if (!ok) return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final id = widget.e['id'] as String;
      await ref.read(employeesRepoProvider).changeStatus(id, s,
          reason: _reason.text.trim().isEmpty
              ? 'Set to $s'
              : _reason.text.trim());
      ref.invalidate(employeeDetailProvider(id));
      ref.invalidate(employeesListProvider);
      if (mounted) {
        _reason.clear();
        toast(context, 'Status updated to $s');
      }
    } catch (e) {
      if (mounted) setState(() => _error = errorMessage(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final hist = (widget.e['statusHistory'] as List?) ?? const [];
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      if (widget.manage)
        Card(
          margin: const EdgeInsets.only(bottom: 16),
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('Change status',
                  style: Theme.of(context).textTheme.titleMedium),
              const SizedBox(height: 12),
              if (_error != null) InlineError(_error!),
              Wrap(spacing: 12, runSpacing: 12, children: [
                SizedBox(
                  width: 220,
                  child: DropdownButtonFormField<String>(
                    initialValue: _status,
                    decoration: InputDecoration(
                        labelText: 'New status (now ${widget.e['status']})'),
                    items: [
                      for (final s in kEmploymentStatuses)
                        if (s != widget.e['status'])
                          DropdownMenuItem(value: s, child: Text(s)),
                    ],
                    onChanged: (v) => setState(() => _status = v),
                  ),
                ),
                SizedBox(
                  width: 300,
                  child: TextField(
                    controller: _reason,
                    decoration: const InputDecoration(labelText: 'Reason'),
                  ),
                ),
                FilledButton(
                  onPressed: _busy || _status == null ? null : _apply,
                  child: const Text('Update status'),
                ),
              ]),
              const SizedBox(height: 12),
              OutlinedButton.icon(
                style: OutlinedButton.styleFrom(foregroundColor: Brand.danger),
                onPressed: _busy
                    ? null
                    : () async {
                        final ok = await confirmDialog(
                          context,
                          'Remove employee',
                          'Remove this employee from the active list? Their login access will be disabled.',
                          action: 'Remove',
                          danger: true,
                        );
                        if (!ok || !mounted) return;
                        try {
                          await ref.read(employeesRepoProvider).remove(
                              widget.e['id'] as String,
                              reason: 'Removed by HR from active employee list');
                          ref.invalidate(employeesListProvider);
                          if (context.mounted) context.go('/employees');
                        } catch (err) {
                          if (mounted) setState(() => _error = errorMessage(err));
                        }
                      },
                icon: const Icon(Icons.person_remove_outlined),
                label: const Text('Remove employee'),
              ),
            ]),
          ),
        ),
      Card(
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('History', style: Theme.of(context).textTheme.titleMedium),
            const SizedBox(height: 8),
            if (hist.isEmpty) const Text('No status changes recorded.'),
            for (final h in hist)
              ListTile(
                dense: true,
                contentPadding: EdgeInsets.zero,
                title: Text('${h['fromStatus'] ?? '—'} → ${h['toStatus']}'),
                subtitle: Text(
                    '${fmtDate(h['effectiveAt'])}${h['reason'] != null ? ' · ${h['reason']}' : ''}'),
              ),
          ]),
        ),
      ),
    ]);
  }
}

class _LoginTab extends ConsumerStatefulWidget {
  const _LoginTab(this.id);
  final String id;

  @override
  ConsumerState<_LoginTab> createState() => _LoginTabState();
}

class _LoginTabState extends ConsumerState<_LoginTab> {
  Json? _info;
  String? _error;
  bool _busy = false;
  final _username = TextEditingController();
  final _pw = TextEditingController();
  final _pw2 = TextEditingController();
  bool _show = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _username.dispose();
    _pw.dispose();
    _pw2.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    try {
      final i = await ref.read(employeesRepoProvider).loginInfo(widget.id);
      if (!mounted) return;
      setState(() {
        _info = i;
        _username.text = (i['username'] ?? '') as String;
      });
    } catch (e) {
      if (mounted) setState(() => _error = errorMessage(e));
    }
  }

  Future<void> _run(Future<Json> Function() f, String ok) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final i = await f();
      if (!mounted) return;
      setState(() => _info = i);
      toast(context, ok);
    } catch (e) {
      if (mounted) setState(() => _error = errorMessage(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _reset() async {
    if (_pw.text.isEmpty) {
      setState(() => _error = 'Enter a new password. Auto-generate is disabled for security.');
      return;
    }
    if (_pw.text.length < 8) {
      setState(() => _error = 'Password must be at least 8 characters.');
      return;
    }
    if (_pw.text != _pw2.text) {
      setState(() => _error = 'Passwords do not match.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final r = await ref
          .read(employeesRepoProvider)
          .resetPassword(widget.id, _pw.text);
      _pw.clear();
      _pw2.clear();
      if (mounted) {
        toast(context,
            'Password reset for ${r['username'] ?? 'user'}. Share it through a secure channel.');
      }
      await _load();
    } catch (e) {
      if (mounted) setState(() => _error = errorMessage(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final i = _info;
    if (i == null) {
      return _error != null ? InlineError(_error!) : const Center(child: CircularProgressIndicator());
    }
    final locked = i['lockedAt'] != null;
    final repo = ref.read(employeesRepoProvider);
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      if (_error != null) InlineError(_error!),
      KeyValueCard('Login account', [
        ('Has login', i['hasLogin'] == true ? 'Yes' : 'No'),
        ('Login ID', i['loginId']),
        ('Username', i['username']),
        ('Account status', i['accountStatus']),
        ('Locked', locked ? 'Yes (${fmtDate(i['lockedAt'])})' : 'No'),
        ('Failed attempts', i['failedLoginAttempts']),
        ('Must change password', i['forcePasswordChange'] == true ? 'Yes' : 'No'),
      ]),
      if (i['hasLogin'] == true) ...[
        Card(
          margin: const EdgeInsets.only(bottom: 16),
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('Username', style: Theme.of(context).textTheme.titleMedium),
              const SizedBox(height: 8),
              Row(children: [
                Expanded(
                  child: TextField(
                    controller: _username,
                    decoration: const InputDecoration(
                        labelText: 'Username (min 5 characters)'),
                  ),
                ),
                const SizedBox(width: 12),
                FilledButton(
                  onPressed: _busy
                      ? null
                      : () {
                          if (_username.text.trim().length < 5) {
                            setState(() => _error =
                                'Username must be at least 5 characters.');
                            return;
                          }
                          _run(
                              () => repo.setUsername(
                                  widget.id, _username.text.trim()),
                              'Username updated.');
                        },
                  child: const Text('Save'),
                ),
              ]),
              const SizedBox(height: 12),
              OutlinedButton.icon(
                onPressed: _busy
                    ? null
                    : () => _run(() => repo.setLocked(widget.id, !locked),
                        locked ? 'Account unlocked.' : 'Account locked.'),
                icon: Icon(locked ? Icons.lock_open : Icons.lock_outline),
                label: Text(locked ? 'Unlock account' : 'Lock account'),
              ),
            ]),
          ),
        ),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('Reset password',
                  style: Theme.of(context).textTheme.titleMedium),
              const SizedBox(height: 8),
              TextField(
                controller: _pw,
                obscureText: !_show,
                decoration: InputDecoration(
                  labelText: 'New password (min 8)',
                  suffixIcon: Row(mainAxisSize: MainAxisSize.min, children: [
                    IconButton(
                      icon: const Icon(Icons.auto_fix_high, size: 20),
                      tooltip: 'Generate',
                      onPressed: () => setState(() {
                        final p = generatePassword();
                        _pw.text = p;
                        _pw2.text = p;
                        _show = true;
                      }),
                    ),
                    IconButton(
                      icon: Icon(
                          _show ? Icons.visibility_off : Icons.visibility,
                          size: 20),
                      onPressed: () => setState(() => _show = !_show),
                    ),
                  ]),
                ),
              ),
              const SizedBox(height: 12),
              TextField(
                controller: _pw2,
                obscureText: !_show,
                decoration:
                    const InputDecoration(labelText: 'Confirm password'),
              ),
              const SizedBox(height: 12),
              FilledButton(
                  onPressed: _busy ? null : _reset,
                  child: const Text('Reset password')),
            ]),
          ),
        ),
      ],
    ]);
  }
}
