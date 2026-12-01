import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/async_body.dart';
import '../../employees/data/employees_repository.dart'
    show EmployeeQuery, EmployeeRow, employeesRepoProvider;
import '../data/shifts_repository.dart';

class ShiftsPage extends ConsumerWidget {
  const ShiftsPage({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final shifts = ref.watch(shiftsProvider);
    final roster = ref.watch(rosterProvider);
    final changes = ref.watch(shiftChangesProvider);
    final date = ref.watch(rosterDateProvider);

    Future<void> openShiftDialog([Shift? s]) async {
      final ok = await showDialog<bool>(
          context: context, builder: (_) => ShiftDialog(shift: s));
      if (ok == true) ref.invalidate(shiftsProvider);
    }

    return SingleChildScrollView(
      child: PageColumn(
        maxWidth: 900,
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Wrap(
            alignment: WrapAlignment.spaceBetween,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              Text('Shift Roster',
                  style: Theme.of(context).textTheme.headlineSmall),
              FilledButton.icon(
                  onPressed: () => openShiftDialog(),
                  icon: const Icon(Icons.add),
                  label: const Text('New shift')),
            ],
          ),
          const SizedBox(height: 16),
          Text('Shifts', style: Theme.of(context).textTheme.titleMedium),
          const SizedBox(height: 8),
          SizedBox(
            child: shifts.when(
              loading: () => const Padding(
                  padding: EdgeInsets.all(16),
                  child: Center(child: CircularProgressIndicator())),
              error: (e, _) => ErrorBanner(
                  message: errorMessage(e),
                  onRetry: () => ref.invalidate(shiftsProvider)),
              data: (list) => Card(
                child: Column(children: [
                  if (list.isEmpty)
                    const ListTile(title: Text('No shifts defined.')),
                  for (final s in list)
                    ListTile(
                      leading: Text(s.code,
                          style: const TextStyle(
                              fontFamily: 'monospace',
                              color: Brand.brand700,
                              fontWeight: FontWeight.w700)),
                      title: Text(s.name),
                      subtitle: Text(
                          '${s.startTime}–${s.endTime}${s.isOvernight ? ' (overnight)' : ''} · break ${s.breakMinutes}m · grace ${s.graceMinutes}m'
                          '${s.isActive ? '' : ' · inactive'}'),
                      trailing: IconButton(
                        tooltip: 'Edit',
                        icon: const Icon(Icons.edit_outlined),
                        onPressed: () => openShiftDialog(s),
                      ),
                    ),
                ]),
              ),
            ),
          ),
          const SizedBox(height: 24),
          Wrap(
            crossAxisAlignment: WrapCrossAlignment.center,
            spacing: 12,
            runSpacing: 8,
            children: [
              Text('Roster for $date',
                  style: Theme.of(context).textTheme.titleMedium),
              OutlinedButton.icon(
                icon: const Icon(Icons.calendar_today, size: 18),
                label: const Text('Change day'),
                onPressed: () async {
                  final d = await showDatePicker(
                    context: context,
                    initialDate: DateTime.parse(date),
                    firstDate: DateTime(2020),
                    lastDate: DateTime(2100),
                  );
                  if (d != null) {
                    ref
                        .read(rosterDateProvider.notifier)
                        .set(DateFormat('yyyy-MM-dd').format(d));
                  }
                },
              ),
              FilledButton.icon(
                icon: const Icon(Icons.person_add_alt),
                label: const Text('Assign employees'),
                onPressed: shifts.hasValue
                    ? () async {
                        final ok = await showDialog<bool>(
                          context: context,
                          builder: (_) => AssignDialog(
                              shifts: shifts.requireValue
                                  .where((s) => s.isActive)
                                  .toList(),
                              date: date),
                        );
                        if (ok == true) ref.invalidate(rosterProvider);
                      }
                    : null,
              ),
            ],
          ),
          const SizedBox(height: 8),
          roster.when(
            loading: () => const Center(child: CircularProgressIndicator()),
            error: (e, _) => ErrorBanner(
                message: errorMessage(e),
                onRetry: () => ref.invalidate(rosterProvider)),
            data: (rows) => Card(
              child: Column(children: [
                if (rows.isEmpty) const ListTile(title: Text('No assignments')),
                for (final r in rows)
                  ListTile(
                    dense: true,
                    title: Text(
                        '${r['employee']?['employeeCode'] ?? ''} ${r['employee']?['firstName'] ?? ''} ${r['employee']?['lastName'] ?? ''}'
                            .trim()),
                    subtitle: Text('${r['employee']?['department'] ?? ''}'),
                    trailing: Text('${r['shift']?['code'] ?? ''}',
                        style: const TextStyle(
                            fontFamily: 'monospace', color: Brand.brand700)),
                  ),
              ]),
            ),
          ),
          const SizedBox(height: 24),
          Text('Pending shift changes',
              style: Theme.of(context).textTheme.titleMedium),
          const SizedBox(height: 8),
          changes.when(
            loading: () => const Center(child: CircularProgressIndicator()),
            error: (e, _) => ErrorBanner(
                message: errorMessage(e),
                onRetry: () => ref.invalidate(shiftChangesProvider)),
            data: (rows) => Card(
              child: Column(children: [
                if (rows.isEmpty) const ListTile(title: Text('None pending')),
                for (final c in rows)
                  ListTile(
                    title: Text(
                        '${c['employee']?['employeeCode'] ?? ''} ${c['employee']?['firstName'] ?? ''} · ${(c['date'] as String).substring(0, 10)}'),
                    subtitle: Text(
                        '${c['fromShift']?['code'] ?? '—'} → ${c['toShift']?['code'] ?? ''}${c['reason'] != null ? '\n${c['reason']}' : ''}'),
                    trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                      TextButton(
                        onPressed: () => _review(context, ref, c, 'APPROVED'),
                        child: const Text('Approve'),
                      ),
                      TextButton(
                        style: TextButton.styleFrom(
                            foregroundColor: Brand.danger),
                        onPressed: () => _review(context, ref, c, 'REJECTED'),
                        child: const Text('Reject'),
                      ),
                    ]),
                  ),
              ]),
            ),
          ),
        ]),
      ),
    );
  }

  Future<void> _review(
      BuildContext context, WidgetRef ref, Json c, String status) async {
    try {
      await ref.read(shiftsRepoProvider).review(c['id'] as String, status);
      ref.invalidate(shiftChangesProvider);
      ref.invalidate(rosterProvider);
    } catch (e) {
      if (context.mounted) toast(context, errorMessage(e));
    }
  }
}

class ShiftDialog extends ConsumerStatefulWidget {
  const ShiftDialog({super.key, this.shift});
  final Shift? shift;

  @override
  ConsumerState<ShiftDialog> createState() => _ShiftDialogState();
}

class _ShiftDialogState extends ConsumerState<ShiftDialog> {
  final _form = GlobalKey<FormState>();
  late final _code = TextEditingController(text: widget.shift?.code);
  late final _name = TextEditingController(text: widget.shift?.name);
  late final _start = TextEditingController(text: widget.shift?.startTime);
  late final _end = TextEditingController(text: widget.shift?.endTime);
  late final _break =
      TextEditingController(text: '${widget.shift?.breakMinutes ?? 0}');
  late final _grace =
      TextEditingController(text: '${widget.shift?.graceMinutes ?? 0}');
  late bool _overnight = widget.shift?.isOvernight ?? false;
  late bool _active = widget.shift?.isActive ?? true;
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    for (final c in [_code, _name, _start, _end, _break, _grace]) {
      c.dispose();
    }
    super.dispose();
  }

  String? _time(String? v) =>
      isValidTime(v) ? null : 'Use HH:MM (24-hour).';

  Future<void> _save() async {
    if (!_form.currentState!.validate()) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    final body = <String, dynamic>{
      'name': _name.text.trim(),
      'startTime': _start.text.trim(),
      'endTime': _end.text.trim(),
      'breakMinutes': int.tryParse(_break.text.trim()) ?? 0,
      'graceMinutes': int.tryParse(_grace.text.trim()) ?? 0,
      'isOvernight': _overnight,
    };
    try {
      final repo = ref.read(shiftsRepoProvider);
      if (widget.shift == null) {
        await repo.create({...body, 'code': _code.text.trim()});
      } else {
        await repo.update(widget.shift!.id, {...body, 'isActive': _active});
      }
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) setState(() => _error = errorMessage(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
        title: Text(widget.shift == null ? 'New shift' : 'Edit shift'),
        content: SizedBox(
          width: 420,
          child: Form(
            key: _form,
            child: SingleChildScrollView(
              child: Column(mainAxisSize: MainAxisSize.min, children: [
                if (_error != null) InlineError(_error!),
                TextFormField(
                  controller: _code,
                  enabled: widget.shift == null,
                  decoration: const InputDecoration(labelText: 'Code'),
                  validator: (v) => (v == null || v.trim().isEmpty)
                      ? 'Code is required.'
                      : null,
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _name,
                  decoration: const InputDecoration(labelText: 'Name'),
                  validator: (v) => (v == null || v.trim().isEmpty)
                      ? 'Name is required.'
                      : null,
                ),
                const SizedBox(height: 12),
                Row(children: [
                  Expanded(
                      child: TextFormField(
                          controller: _start,
                          decoration:
                              const InputDecoration(labelText: 'Start (HH:MM)'),
                          validator: _time)),
                  const SizedBox(width: 12),
                  Expanded(
                      child: TextFormField(
                          controller: _end,
                          decoration:
                              const InputDecoration(labelText: 'End (HH:MM)'),
                          validator: _time)),
                ]),
                const SizedBox(height: 12),
                Row(children: [
                  Expanded(
                      child: TextFormField(
                          controller: _break,
                          keyboardType: TextInputType.number,
                          decoration: const InputDecoration(
                              labelText: 'Break (min)'))),
                  const SizedBox(width: 12),
                  Expanded(
                      child: TextFormField(
                          controller: _grace,
                          keyboardType: TextInputType.number,
                          decoration: const InputDecoration(
                              labelText: 'Grace (min)'))),
                ]),
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  title: const Text('Overnight shift'),
                  value: _overnight,
                  onChanged: (v) => setState(() => _overnight = v),
                ),
                if (widget.shift != null)
                  SwitchListTile(
                    contentPadding: EdgeInsets.zero,
                    title: const Text('Active'),
                    value: _active,
                    onChanged: (v) => setState(() => _active = v),
                  ),
              ]),
            ),
          ),
        ),
        actions: [
          TextButton(
              onPressed: _busy ? null : () => Navigator.pop(context, false),
              child: const Text('Cancel')),
          FilledButton(
              onPressed: _busy ? null : _save,
              child: Text(_busy ? 'Saving…' : 'Save')),
        ],
      );
}

/// Assign one or more employees to a shift on [date].
class AssignDialog extends ConsumerStatefulWidget {
  const AssignDialog({super.key, required this.shifts, required this.date});
  final List<Shift> shifts;
  final String date;

  @override
  ConsumerState<AssignDialog> createState() => _AssignDialogState();
}

class _AssignDialogState extends ConsumerState<AssignDialog> {
  String? _shiftId;
  final _selected = <String>{};
  List<EmployeeRow>? _employees;
  String? _error;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    ref
        .read(employeesRepoProvider)
        .list(const EmployeeQuery(pageSize: 100))
        .then((p) {
      if (mounted) setState(() => _employees = p.items);
    }).catchError((Object e) {
      if (mounted) setState(() => _error = errorMessage(e));
    });
  }

  Future<void> _save() async {
    if (_shiftId == null || _selected.isEmpty) {
      setState(() => _error = 'Select a shift and at least one employee.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final repo = ref.read(shiftsRepoProvider);
      if (_selected.length == 1) {
        await repo.assign(_selected.first, _shiftId!, widget.date);
      } else {
        await repo.assignBulk(_selected.toList(), _shiftId!, widget.date);
      }
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) setState(() => _error = errorMessage(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
        title: Text('Assign shift for ${widget.date}'),
        content: SizedBox(
          width: 420,
          height: 420,
          child: Column(children: [
            if (_error != null) InlineError(_error!),
            DropdownButtonFormField<String>(
              initialValue: _shiftId,
              decoration: const InputDecoration(labelText: 'Shift'),
              items: [
                for (final s in widget.shifts)
                  DropdownMenuItem(
                      value: s.id, child: Text('${s.code} · ${s.name}')),
              ],
              onChanged: (v) => setState(() => _shiftId = v),
            ),
            const SizedBox(height: 8),
            Expanded(
              child: _employees == null
                  ? const Center(child: CircularProgressIndicator())
                  : ListView(children: [
                      for (final e in _employees!)
                        CheckboxListTile(
                          dense: true,
                          value: _selected.contains(e.id),
                          title: Text('${e.code}  ${e.fullName}'),
                          onChanged: (v) => setState(() {
                            v == true
                                ? _selected.add(e.id)
                                : _selected.remove(e.id);
                          }),
                        ),
                    ]),
            ),
          ]),
        ),
        actions: [
          TextButton(
              onPressed: _busy ? null : () => Navigator.pop(context, false),
              child: const Text('Cancel')),
          FilledButton(
              onPressed: _busy ? null : _save,
              child: Text('Assign (${_selected.length})')),
        ],
      );
}
