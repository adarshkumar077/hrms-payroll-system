import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/util/dates.dart';
import '../data/leave_models.dart';
import '../data/leave_repository.dart';
import '../data/leave_validation.dart';

class ApplyLeaveForm extends ConsumerStatefulWidget {
  const ApplyLeaveForm(
      {super.key, required this.types, required this.balances, this.onApplied, this.initialFrom, this.initialTo});

  final List<LeaveType> types;
  final List<LeaveBalance> balances;
  final VoidCallback? onApplied;
  final DateTime? initialFrom;
  final DateTime? initialTo;

  @override
  ConsumerState<ApplyLeaveForm> createState() => _ApplyLeaveFormState();
}

class _ApplyLeaveFormState extends ConsumerState<ApplyLeaveForm> {
  LeaveType? _type;
  DateTime? _from;
  DateTime? _to;
  bool _half = false;
  String _session = 'FIRST';
  final _reason = TextEditingController();
  final _other = TextEditingController();
  final _attachment = TextEditingController();
  String? _error;
  String? _success;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    _from = widget.initialFrom;
    _to = widget.initialTo;
  }

  @override
  void dispose() {
    _reason.dispose();
    _other.dispose();
    _attachment.dispose();
    super.dispose();
  }

  num? get _available {
    final t = _type;
    if (t == null) return null;
    for (final b in widget.balances) {
      if (b.leaveTypeId == t.id) return b.available;
    }
    return null;
  }

  Future<void> _pick(bool isFrom) async {
    final now = DateTime.now();
    final d = await showDatePicker(
      context: context,
      initialDate: (isFrom ? _from : _to) ?? now,
      firstDate: DateTime(now.year - 1),
      lastDate: DateTime(now.year + 2),
    );
    if (d == null) return;
    setState(() {
      if (isFrom) {
        _from = d;
        if (_to == null || _to!.isBefore(d)) _to = d;
      } else {
        _to = d;
      }
      if (_half) _to = _from;
    });
  }

  Future<void> _submit() async {
    final err = validateLeave(
      type: _type,
      from: _from,
      to: _to,
      halfDay: _half,
      halfDaySession: _session,
      otherNote: _other.text,
      attachmentUrl: _attachment.text,
      available: _available,
    );
    if (err != null) {
      setState(() {
        _error = err;
        _success = null;
      });
      return;
    }
    setState(() {
      _error = null;
      _busy = true;
    });
    try {
      await ref.read(leaveRepoProvider).apply(ApplyRequest(
            leaveTypeId: _type!.id,
            fromDate: dateKey(_from!),
            toDate: dateKey(_half ? _from! : _to!),
            isHalfDay: _half,
            halfDaySession: _half ? _session : null,
            reason: _reason.text.trim(),
            otherTypeNote: _other.text.trim(),
            attachmentUrl: _attachment.text.trim(),
          ));
      if (!mounted) return;
      setState(() => _success = 'Leave request submitted.');
      widget.onApplied?.call();
    } catch (e) {
      if (mounted) setState(() => _error = errorMessage(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final fmt = DateFormat('d MMM yyyy');
    final t = _type;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        DropdownButtonFormField<LeaveType>(
          key: const ValueKey('leave-type'),
          initialValue: _type,
          decoration: const InputDecoration(labelText: 'Leave type'),
          items: [
            for (final lt in widget.types.where((e) => e.isActive))
              DropdownMenuItem(value: lt, child: Text('${lt.name} (${lt.code})')),
          ],
          onChanged: (v) => setState(() {
            _type = v;
            if (v != null && !v.allowHalfDay) _half = false;
          }),
        ),
        if (_available != null)
          Padding(
            padding: const EdgeInsets.only(top: 4),
            child: Text('Available: $_available',
                style: const TextStyle(color: Brand.ink500)),
          ),
        if (t?.code == 'PL')
          const Padding(
            padding: EdgeInsets.only(top: 4),
            child: Text('Maximum 1 PL can be approved per calendar month.',
                key: ValueKey('pl-max-hint'),
                style: TextStyle(color: Brand.warning)),
          ),
        const SizedBox(height: 12),
        Row(children: [
          Expanded(
            child: OutlinedButton.icon(
              key: const ValueKey('from-date'),
              icon: const Icon(Icons.event, size: 18),
              label: Text(_from == null ? 'From date' : fmt.format(_from!)),
              onPressed: () => _pick(true),
            ),
          ),
          const SizedBox(width: 8),
          Expanded(
            child: OutlinedButton.icon(
              key: const ValueKey('to-date'),
              icon: const Icon(Icons.event, size: 18),
              label: Text(_to == null ? 'To date' : fmt.format(_to!)),
              onPressed: _half ? null : () => _pick(false),
            ),
          ),
        ]),
        if (t == null || t.allowHalfDay)
          SwitchListTile(
            key: const ValueKey('half-day'),
            contentPadding: EdgeInsets.zero,
            title: const Text('Half day'),
            value: _half,
            onChanged: (v) => setState(() {
              _half = v;
              if (v && _from != null) _to = _from;
            }),
          ),
        if (_half)
          SegmentedButton<String>(
            segments: const [
              ButtonSegment(value: 'FIRST', label: Text('First half')),
              ButtonSegment(value: 'SECOND', label: Text('Second half')),
            ],
            selected: {_session},
            onSelectionChanged: (s) => setState(() => _session = s.first),
          ),
        if (_from != null && _to != null)
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Text(
                'Days requested: ${leaveDays(_from!, _to!, halfDay: _half)}',
                style: const TextStyle(color: Brand.ink500)),
          ),
        const SizedBox(height: 8),
        if (t?.code == 'OTHER')
          TextField(
              controller: _other,
              decoration:
                  const InputDecoration(labelText: 'Describe the leave type')),
        if (t?.requiresAttachment == true)
          TextField(
              controller: _attachment,
              decoration: const InputDecoration(
                  labelText: 'Attachment link (required)')),
        TextField(
          controller: _reason,
          maxLines: 2,
          decoration: const InputDecoration(labelText: 'Reason'),
        ),
        const SizedBox(height: 12),
        if (_error != null)
          Padding(
            padding: const EdgeInsets.only(bottom: 8),
            child: Text(_error!, style: const TextStyle(color: Brand.danger)),
          ),
        if (_success != null)
          Padding(
            padding: const EdgeInsets.only(bottom: 8),
            child: Text(_success!, style: const TextStyle(color: Brand.success)),
          ),
        FilledButton(
          onPressed: _busy ? null : _submit,
          child: Text(_busy ? 'Submitting...' : 'Apply for leave'),
        ),
      ],
    );
  }
}
