import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/async_body.dart';
import '../data/employees_repository.dart';

const kAllowanceFields = <(String, String)>[
  ('basic', 'Basic Salary'),
  ('hra', 'HRA'),
  ('medical', 'Medical Allowance'),
  ('travel', 'Travel Allowance'),
  ('internet', 'Internet Allowance'),
  ('overtime', 'Overtime'),
  ('bonus', 'Bonus'),
  ('incentive', 'Incentive'),
  ('special', 'Special Allowance'),
];

const kPtStates = <(String, String)>[
  ('NONE', 'None / not applicable'),
  ('MH', 'Maharashtra'),
  ('KA', 'Karnataka'),
  ('WB', 'West Bengal'),
  ('TN', 'Tamil Nadu'),
  ('TS', 'Telangana'),
  ('AP', 'Andhra Pradesh'),
  ('GJ', 'Gujarat'),
];

final _money = NumberFormat.currency(locale: 'en_IN', symbol: '₹');
String money(Object? v) => _money.format((v as num?) ?? 0);

double _num(Object? v) => v is num ? v.toDouble() : double.tryParse('$v') ?? 0;

/// Builds the PayrollConfigBodyDto from loaded state. Only keys the API DTO
/// declares are sent (it rejects unknown properties).
Json buildPayrollBody({
  required double gross,
  required String salaryType,
  required String effectiveFrom,
  required int workingDays,
  required Map<String, double> allowances,
  required List<Json> customAllowances,
  required Json deductions,
  required String taxRegime,
  required double declared,
  required String ptState,
}) {
  Json pick(Object? raw, List<String> keys) {
    final m = raw is Map ? raw : const {};
    return {
      for (final k in keys)
        if (m[k] != null) k: m[k],
    };
  }

  Json cleanCustom(Json c) => {
        'name': (c['name'] ?? '').toString().trim(),
        'amount': _num(c['amount']),
        if (c['description'] != null) 'description': c['description'],
      };

  return {
    'grossMonthly': gross,
    'salaryType': salaryType,
    'effectiveFrom': effectiveFrom,
    'workingDays': workingDays,
    'allowances': {
      for (final (k, _) in kAllowanceFields) k: allowances[k] ?? 0,
      'custom': [
        for (final c in customAllowances)
          if ((c['name'] ?? '').toString().trim().isNotEmpty)
            {'name': c['name'].toString().trim(), 'amount': _num(c['amount'])},
      ],
    },
    'deductions': {
      'pf': pick(deductions['pf'], ['enabled', 'mode', 'value', 'amount']),
      'tds': pick(deductions['tds'], ['enabled', 'mode', 'value', 'amount']),
      'esi': pick(deductions['esi'], ['enabled', 'mode', 'value', 'amount']),
      'professionalTax':
          pick(deductions['professionalTax'], ['enabled', 'mode', 'value', 'amount']),
      'esd': pick(deductions['esd'],
          ['enabled', 'amount', 'value', 'type', 'totalAmount', 'deductedToDate']),
      'custom': [
        for (final c in ((deductions['custom'] as List?) ?? const []))
          if (((c as Map)['name'] ?? '').toString().trim().isNotEmpty)
            cleanCustom(c.cast<String, dynamic>()),
      ],
    },
    'taxRegime': taxRegime,
    if (taxRegime == 'OLD') 'oldRegimeDeclaredDeductions': declared,
    'ptState': ptState,
  };
}

class EmployeeSalaryTab extends ConsumerStatefulWidget {
  const EmployeeSalaryTab(
      {super.key, required this.employeeId, required this.canEdit});
  final String employeeId;
  final bool canEdit;

  @override
  ConsumerState<EmployeeSalaryTab> createState() => _EmployeeSalaryTabState();
}

class _EmployeeSalaryTabState extends ConsumerState<EmployeeSalaryTab> {
  bool _loading = true;
  bool _saving = false;
  String? _error;
  final _gross = TextEditingController();
  final _declared = TextEditingController();
  final _allowCtl = <String, TextEditingController>{};
  String _salaryType = 'MONTHLY';
  String _effectiveFrom = DateFormat('yyyy-MM-dd').format(DateTime.now());
  int _workingDays = 30;
  String _taxRegime = 'NEW';
  String _ptState = 'NONE';
  List<Json> _customAllow = [];
  Json _deductions = {};
  Json? _preview;
  Timer? _debounce;

  @override
  void initState() {
    super.initState();
    for (final (k, _) in kAllowanceFields) {
      _allowCtl[k] = TextEditingController();
    }
    _load();
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _gross.dispose();
    _declared.dispose();
    for (final c in _allowCtl.values) {
      c.dispose();
    }
    super.dispose();
  }

  String _n(Object? v) {
    final d = _num(v);
    return d == 0 ? '' : (d == d.roundToDouble() ? d.toInt().toString() : '$d');
  }

  Future<void> _load() async {
    try {
      final cfg = await ref.read(employeesRepoProvider).payrollConfig(widget.employeeId);
      if (!mounted) return;
      final conf = (cfg['config'] as Map?) ?? const {};
      final al = (conf['allowances'] as Map?) ?? const {};
      final de = (conf['deductions'] as Map?) ?? const {};
      setState(() {
        _gross.text = _n(cfg['grossMonthly']);
        _salaryType = cfg['salaryType'] == 'DAILY' ? 'DAILY' : 'MONTHLY';
        _effectiveFrom = dateOnly(cfg['effectiveFrom']) ?? _effectiveFrom;
        _workingDays = (cfg['workingDays'] as num?)?.toInt() ?? 30;
        for (final (k, _) in kAllowanceFields) {
          _allowCtl[k]!.text = _n(al[k]);
        }
        _customAllow = [
          for (final c in ((al['custom'] as List?) ?? const []))
            (c as Map).cast<String, dynamic>(),
        ];
        _deductions = {
          for (final e in de.entries)
            '${e.key}': e.value is Map
                ? (e.value as Map).cast<String, dynamic>()
                : e.value,
        };
        _taxRegime = cfg['taxRegime'] == 'OLD' ? 'OLD' : 'NEW';
        _declared.text = _n(cfg['oldRegimeDeclaredDeductions']);
        final pt = cfg['ptState'] as String?;
        _ptState = kPtStates.any((s) => s.$1 == pt) ? pt! : 'NONE';
        _preview = (cfg['preview'] as Map?)?.cast<String, dynamic>();
        _loading = false;
      });
    } catch (e) {
      if (mounted) {
        setState(() {
          _error = errorMessage(e);
          _loading = false;
        });
      }
    }
  }

  Json _body() => buildPayrollBody(
        gross: _num(_gross.text),
        salaryType: _salaryType,
        effectiveFrom: _effectiveFrom,
        workingDays: _workingDays,
        allowances: {
          for (final e in _allowCtl.entries) e.key: _num(e.value.text),
        },
        customAllowances: _customAllow,
        deductions: _deductions,
        taxRegime: _taxRegime,
        declared: _num(_declared.text),
        ptState: _ptState,
      );

  void _schedulePreview() {
    if (!widget.canEdit) return;
    _debounce?.cancel();
    _debounce = Timer(const Duration(milliseconds: 500), () async {
      try {
        final p = await ref
            .read(employeesRepoProvider)
            .previewPayrollConfig(widget.employeeId, _body());
        if (mounted) setState(() => _preview = p);
      } catch (_) {/* keep last preview */}
    });
  }

  Json _ded(String k) {
    final v = _deductions[k];
    if (v is Map<String, dynamic>) return v;
    final m = <String, dynamic>{};
    _deductions[k] = m;
    return m;
  }

  Future<void> _save() async {
    if (_num(_gross.text) < 0) {
      setState(() => _error = 'Gross salary cannot be negative.');
      return;
    }
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await ref
          .read(employeesRepoProvider)
          .savePayrollConfig(widget.employeeId, _body());
      if (mounted) toast(context, 'Salary configuration saved.');
    } catch (e) {
      if (mounted) setState(() => _error = errorMessage(e));
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  Future<void> _pickDate() async {
    final init = DateTime.tryParse(_effectiveFrom) ?? DateTime.now();
    final d = await showDatePicker(
      context: context,
      initialDate: init,
      firstDate: DateTime(2000),
      lastDate: DateTime(2100),
    );
    if (d != null) {
      setState(() => _effectiveFrom = DateFormat('yyyy-MM-dd').format(d));
      _schedulePreview();
    }
  }

  Widget _numField(String label, TextEditingController c) => TextField(
        controller: c,
        enabled: widget.canEdit,
        keyboardType: const TextInputType.numberWithOptions(decimal: true),
        decoration: InputDecoration(labelText: label),
        onChanged: (_) => _schedulePreview(),
      );

  Widget _toggle(String label, String key) => SwitchListTile(
        dense: true,
        contentPadding: EdgeInsets.zero,
        title: Text(label),
        value: _ded(key)['enabled'] == true,
        onChanged: widget.canEdit
            ? (v) {
                setState(() => _ded(key)['enabled'] = v);
                _schedulePreview();
              }
            : null,
      );

  Widget _customList(String title, List<Json> list, void Function() changed) =>
      Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text(title, style: const TextStyle(fontWeight: FontWeight.w600)),
        for (var i = 0; i < list.length; i++)
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Row(children: [
              Expanded(
                child: TextFormField(
                  key: ValueKey('$title-n-$i-${list.length}'),
                  initialValue: '${list[i]['name'] ?? ''}',
                  enabled: widget.canEdit,
                  decoration: const InputDecoration(labelText: 'Name'),
                  onChanged: (v) {
                    list[i]['name'] = v;
                    changed();
                  },
                ),
              ),
              const SizedBox(width: 8),
              SizedBox(
                width: 120,
                child: TextFormField(
                  key: ValueKey('$title-a-$i-${list.length}'),
                  initialValue: _n(list[i]['amount']),
                  enabled: widget.canEdit,
                  keyboardType: TextInputType.number,
                  decoration: const InputDecoration(labelText: 'Amount'),
                  onChanged: (v) {
                    list[i]['amount'] = _num(v);
                    changed();
                  },
                ),
              ),
              if (widget.canEdit)
                IconButton(
                  icon: const Icon(Icons.close),
                  onPressed: () {
                    setState(() => list.removeAt(i));
                    changed();
                  },
                ),
            ]),
          ),
        if (widget.canEdit)
          TextButton.icon(
            onPressed: () {
              setState(() => list.add({'name': '', 'amount': 0}));
            },
            icon: const Icon(Icons.add),
            label: const Text('Add'),
          ),
      ]);

  @override
  Widget build(BuildContext context) {
    if (_loading) return const Center(child: CircularProgressIndicator());
    final p = _preview;
    final custDed = ((_deductions['custom'] as List?) ?? const [])
        .map((e) => (e as Map).cast<String, dynamic>())
        .toList();
    if (_deductions['custom'] is! List) _deductions['custom'] = custDed;

    Widget grid(List<Widget> kids) => LayoutBuilder(builder: (c, cs) {
          final cols = cs.maxWidth >= 700 ? 2 : 1;
          final w = (cs.maxWidth - (cols - 1) * 12) / cols;
          return Wrap(spacing: 12, runSpacing: 12, children: [
            for (final k in kids) SizedBox(width: w, child: k),
          ]);
        });

    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      if (_error != null) InlineError(_error!),
      if (!widget.canEdit)
        const Padding(
          padding: EdgeInsets.only(bottom: 12),
          child: Text('Read-only. Only Super Admin or HR can edit salary.',
              style: TextStyle(color: Brand.ink500)),
        ),
      Card(
        margin: const EdgeInsets.only(bottom: 16),
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('Salary structure',
                style: Theme.of(context).textTheme.titleMedium),
            const SizedBox(height: 12),
            grid([
              _numField('Gross monthly salary', _gross),
              DropdownButtonFormField<String>(
                key: ValueKey('st-$_salaryType'),
                initialValue: _salaryType,
                decoration: const InputDecoration(labelText: 'Salary type'),
                items: const [
                  DropdownMenuItem(value: 'MONTHLY', child: Text('Monthly')),
                  DropdownMenuItem(value: 'DAILY', child: Text('Daily')),
                ],
                onChanged: widget.canEdit
                    ? (v) {
                        setState(() => _salaryType = v!);
                        _schedulePreview();
                      }
                    : null,
              ),
              InkWell(
                onTap: widget.canEdit ? _pickDate : null,
                child: InputDecorator(
                  decoration: const InputDecoration(labelText: 'Effective from'),
                  child: Text(_effectiveFrom),
                ),
              ),
              DropdownButtonFormField<String>(
                key: ValueKey('tr-$_taxRegime'),
                initialValue: _taxRegime,
                decoration: const InputDecoration(labelText: 'Tax regime'),
                items: const [
                  DropdownMenuItem(value: 'NEW', child: Text('New regime (default)')),
                  DropdownMenuItem(value: 'OLD', child: Text('Old regime')),
                ],
                onChanged: widget.canEdit
                    ? (v) {
                        setState(() => _taxRegime = v!);
                        _schedulePreview();
                      }
                    : null,
              ),
              if (_taxRegime == 'OLD')
                _numField('Declared deductions (old regime)', _declared),
              DropdownButtonFormField<String>(
                key: ValueKey('pt-$_ptState'),
                initialValue: _ptState,
                decoration:
                    const InputDecoration(labelText: 'Professional tax state'),
                items: [
                  for (final (v, l) in kPtStates)
                    DropdownMenuItem(value: v, child: Text(l)),
                ],
                onChanged: widget.canEdit
                    ? (v) {
                        setState(() => _ptState = v!);
                        _schedulePreview();
                      }
                    : null,
              ),
            ]),
          ]),
        ),
      ),
      Card(
        margin: const EdgeInsets.only(bottom: 16),
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('Allowances', style: Theme.of(context).textTheme.titleMedium),
            const SizedBox(height: 12),
            grid([
              for (final (k, l) in kAllowanceFields) _numField(l, _allowCtl[k]!),
            ]),
            const SizedBox(height: 12),
            _customList('Custom allowances', _customAllow, _schedulePreview),
          ]),
        ),
      ),
      Card(
        margin: const EdgeInsets.only(bottom: 16),
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('Deductions', style: Theme.of(context).textTheme.titleMedium),
            _toggle('Provident Fund (PF)', 'pf'),
            _toggle('Income tax (TDS)', 'tds'),
            _toggle('ESI', 'esi'),
            _toggle('Professional tax', 'professionalTax'),
            _toggle('Employee security deposit (ESD)', 'esd'),
            const SizedBox(height: 8),
            _customList('Custom deductions', custDed, _schedulePreview),
          ]),
        ),
      ),
      if (p != null)
        Card(
          margin: const EdgeInsets.only(bottom: 16),
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('Monthly preview',
                  style: Theme.of(context).textTheme.titleMedium),
              const SizedBox(height: 8),
              for (final (l, k) in const [
                ('Gross salary', 'grossSalary'),
                ('PF', 'pf'),
                ('ESI', 'esi'),
                ('TDS', 'tds'),
                ('Professional tax', 'professionalTax'),
                ('ESD', 'esd'),
                ('Other deductions', 'otherDeductions'),
                ('Total deductions', 'totalDeductions'),
                ('Net salary', 'netSalary'),
              ])
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 2),
                  child: Row(mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
                    Text(l),
                    Text(money(p[k]),
                        style: TextStyle(
                            fontWeight:
                                k == 'netSalary' ? FontWeight.w700 : null)),
                  ]),
                ),
            ]),
          ),
        ),
      if (widget.canEdit)
        Align(
          alignment: Alignment.centerLeft,
          child: FilledButton(
            onPressed: _saving ? null : _save,
            child: Text(_saving ? 'Saving…' : 'Save salary configuration'),
          ),
        ),
    ]);
  }
}

class PayrollHistoryTab extends ConsumerWidget {
  const PayrollHistoryTab({super.key, required this.employeeId});
  final String employeeId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    return FutureBuilder<List<Json>>(
      future: ref.read(employeesRepoProvider).payrollHistory(employeeId),
      builder: (context, snap) {
        if (snap.connectionState != ConnectionState.done) {
          return const Center(child: CircularProgressIndicator());
        }
        if (snap.hasError) {
          return ErrorBanner(message: errorMessage(snap.error!));
        }
        final rows = snap.data ?? const [];
        if (rows.isEmpty) {
          return const Text('No payroll history yet.',
              style: TextStyle(color: Brand.ink500));
        }
        return Card(
          child: Column(children: [
            for (final r in rows)
              ListTile(
                title: Text(
                    '${DateFormat('MMMM').format(DateTime(2000, (r['month'] as num?)?.toInt() ?? 1))} ${r['year']}'),
                subtitle: Text(
                    'Status ${r['status'] ?? '—'}  ·  Gross ${money(r['grossSalary'] ?? r['totalEarnings'])}  ·  Deductions ${money(r['totalDeductions'])}'),
                trailing: Text(money(r['netSalary']),
                    style: const TextStyle(fontWeight: FontWeight.w700)),
              ),
          ]),
        );
      },
    );
  }
}
