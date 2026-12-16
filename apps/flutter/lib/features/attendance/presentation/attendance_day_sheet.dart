import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/util/dates.dart';
import '../../../core/util/open_link.dart';
import '../../../core/widgets/async_body.dart';
import '../../../core/widgets/page_parts.dart';
import '../../auth/data/auth_controller.dart';
import '../data/attendance_models.dart';
import '../data/attendance_repository.dart';
import '../data/ledger_models.dart';

/// Opens the day sheet (record detail, locations, edit history and, for
/// SA/HR/ADMIN only, the edit form). Resolves to true when a change was saved.
Future<bool?> showAttendanceDaySheet(
  BuildContext context, {
  required String employeeId,
  required String employeeName,
  required String date,
}) =>
    showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      constraints: const BoxConstraints(maxWidth: 680),
      builder: (_) => AttendanceDaySheet(
          employeeId: employeeId, employeeName: employeeName, date: date),
    );

class AttendanceBadge extends StatelessWidget {
  const AttendanceBadge(this.label, this.color, {super.key});
  final String label;
  final Color color;
  @override
  Widget build(BuildContext context) => StatusChip(label, color: color);
}

class AttendanceDaySheet extends ConsumerWidget {
  const AttendanceDaySheet(
      {super.key,
      required this.employeeId,
      required this.employeeName,
      required this.date});
  final String employeeId;
  final String employeeName;
  final String date;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final user = ref.watch(authControllerProvider).user;
    // Employees never get edit controls or location links.
    final admin = user?.isAdminRole ?? false;
    final q = (employeeId: employeeId, date: date);
    final detail = ref.watch(recordDetailProvider(q));
    return SafeArea(
      child: Padding(
        padding: EdgeInsets.only(
            bottom: MediaQuery.viewInsetsOf(context).bottom,
            left: 16,
            right: 16),
        child: SingleChildScrollView(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(employeeName,
                  style: Theme.of(context).textTheme.titleLarge),
              Text(date, style: const TextStyle(color: Brand.ink500)),
              const SizedBox(height: 12),
              detail.when(
                loading: () => const Padding(
                    padding: EdgeInsets.all(32),
                    child: Center(child: CircularProgressIndicator())),
                error: (e, _) => ErrorBanner(
                    message: errorMessage(e),
                    onRetry: () => ref.invalidate(recordDetailProvider(q))),
                data: (d) => _DayBody(detail: d, admin: admin, employeeId: employeeId, date: date),
              ),
              const SizedBox(height: 16),
            ],
          ),
        ),
      ),
    );
  }
}

class _DayBody extends StatelessWidget {
  const _DayBody(
      {required this.detail,
      required this.admin,
      required this.employeeId,
      required this.date});
  final RecordDetail detail;
  final bool admin;
  final String employeeId;
  final String date;

  @override
  Widget build(BuildContext context) {
    final d = detail;
    final status = d.status ?? AttStatus.none;
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      Wrap(spacing: 8, runSpacing: 6, children: [
        AttendanceBadge(AttStatus.label(status), AttStatus.color(status)),
        if (d.isLate) const AttendanceBadge('Late', Brand.warning),
        if (d.missingCheckout)
          const AttendanceBadge('Missing checkout', Brand.danger),
        if (d.statusOverride)
          const AttendanceBadge('Set by admin', Brand.brand600),
      ]),
      const SizedBox(height: 12),
      KeyValue('Check-in', timeOf(d.checkInAt)),
      KeyValue('Check-out', timeOf(d.checkOutAt)),
      if ((d.note ?? '').isNotEmpty) KeyValue('Note', d.note!),
      if (admin) ...[
        const SizedBox(height: 8),
        Wrap(spacing: 8, children: [
          if ((d.checkInMapsUrl ?? '').isNotEmpty)
            MapsLinkButton(
                key: const ValueKey('maps-in'),
                label: 'Check-in location',
                url: d.checkInMapsUrl!),
          if ((d.checkOutMapsUrl ?? '').isNotEmpty)
            MapsLinkButton(
                key: const ValueKey('maps-out'),
                label: 'Check-out location',
                url: d.checkOutMapsUrl!),
        ]),
      ],
      const Divider(height: 28),
      Text('Edit history', style: Theme.of(context).textTheme.titleSmall),
      const SizedBox(height: 6),
      if (d.auditLogs.isEmpty)
        const Text('No edits yet.', style: TextStyle(color: Brand.ink500))
      else
        for (final a in d.auditLogs) _AuditTile(entry: a),
      if (admin) ...[
        const Divider(height: 28),
        Text('Edit attendance', style: Theme.of(context).textTheme.titleSmall),
        const SizedBox(height: 8),
        AttendanceEditForm(
            detail: d, employeeId: employeeId, date: date),
      ],
    ]);
  }
}

class _AuditTile extends StatelessWidget {
  const _AuditTile({required this.entry});
  final AuditEntry entry;

  @override
  Widget build(BuildContext context) {
    final who = (entry.actorName ?? '').isEmpty ? 'unknown' : entry.actorName!;
    final when = dateTimeLabel(entry.createdAt);
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 4),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text('edited by $who${when.isEmpty ? '' : ' on $when'}',
            style: const TextStyle(fontWeight: FontWeight.w600)),
        if ((entry.note ?? '').isNotEmpty)
          Text(entry.note!, style: const TextStyle(color: Brand.ink500)),
      ]),
    );
  }
}

/// "Open in Google Maps" link button (admins only; callers gate it).
class MapsLinkButton extends StatelessWidget {
  const MapsLinkButton({super.key, required this.label, required this.url});
  final String label;
  final String url;

  @override
  Widget build(BuildContext context) => OutlinedButton.icon(
        icon: const Icon(Icons.place_outlined, size: 18),
        label: Text('$label: Open in Google Maps'),
        onPressed: () async {
          final ok = await openLink(url);
          if (!ok && context.mounted) {
            showSnack(context, 'Could not open the map link.', error: true);
          }
        },
      );
}

/// SA/HR/ADMIN edit form: status, in/out, late, note (required).
class AttendanceEditForm extends ConsumerStatefulWidget {
  const AttendanceEditForm(
      {super.key,
      required this.detail,
      required this.employeeId,
      required this.date});
  final RecordDetail detail;
  final String employeeId;
  final String date;

  @override
  ConsumerState<AttendanceEditForm> createState() => _AttendanceEditFormState();
}

class _AttendanceEditFormState extends ConsumerState<AttendanceEditForm> {
  late String? _status = AttStatus.all.contains(widget.detail.status)
      ? widget.detail.status
      : null;
  late ({int hour, int minute})? _in = istClock(widget.detail.checkInAt);
  late ({int hour, int minute})? _out = istClock(widget.detail.checkOutAt);
  late bool _late = widget.detail.isLate;
  late final _lateMin = TextEditingController(
      text: widget.detail.lateMinutes > 0 ? '${widget.detail.lateMinutes}' : '');
  final _note = TextEditingController();
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    _lateMin.dispose();
    _note.dispose();
    super.dispose();
  }

  Future<({int hour, int minute})?> _pick(({int hour, int minute})? cur) async {
    final t = await showTimePicker(
        context: context,
        initialTime: TimeOfDay(hour: cur?.hour ?? 10, minute: cur?.minute ?? 0));
    return t == null ? null : (hour: t.hour, minute: t.minute);
  }

  Future<void> _save() async {
    final d = widget.detail;
    final note = _note.text.trim();
    if (note.isEmpty) {
      setState(() => _error = 'A note explaining the change is required.');
      return;
    }
    final origIn = istClock(d.checkInAt);
    final origOut = istClock(d.checkOutAt);
    bool changed(({int hour, int minute})? a, ({int hour, int minute})? b) =>
        a?.hour != b?.hour || a?.minute != b?.minute;
    final statusChanged = _status != null && _status != d.status;
    final inChanged = _in != null && changed(_in, origIn);
    final outChanged = _out != null && changed(_out, origOut);
    final lateChanged = _late != d.isLate;
    final lateMin = int.tryParse(_lateMin.text.trim());
    final lateMinChanged = _late && lateMin != null && lateMin != d.lateMinutes;
    if (!statusChanged && !inChanged && !outChanged && !lateChanged && !lateMinChanged) {
      setState(() => _error = 'Change at least one field before saving.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(attendanceRepoProvider).editRecord(
            widget.employeeId,
            widget.date,
            AttendanceEdit(
              status: statusChanged ? _status : null,
              checkInAt: inChanged ? istIso(widget.date, _in!.hour, _in!.minute) : null,
              checkOutAt: outChanged ? istIso(widget.date, _out!.hour, _out!.minute) : null,
              isLate: lateChanged ? _late : null,
              lateMinutes: lateMinChanged ? lateMin : null,
              note: note,
            ),
          );
      ref.invalidate(recordDetailProvider);
      if (mounted) {
        showSnack(context, 'Attendance updated.');
        Navigator.pop(context, true);
      }
    } catch (e) {
      // 409 (payroll locked) and 400 carry the server's message.
      if (mounted) setState(() => _error = errorMessage(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Widget _timeField(String label, ({int hour, int minute})? v, Key key,
          ValueChanged<({int hour, int minute})?> set) =>
      InkWell(
        key: key,
        onTap: () async {
          final r = await _pick(v);
          if (r != null) setState(() => set(r));
        },
        child: InputDecorator(
          decoration: InputDecoration(
              labelText: '$label (IST)',
              suffixIcon: const Icon(Icons.access_time, size: 18)),
          child: Text(clockLabel(v)),
        ),
      );

  @override
  Widget build(BuildContext context) {
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      if (_error != null) InlineError(_error!),
      DropdownButtonFormField<String>(
        key: const ValueKey('edit-status'),
        initialValue: _status,
        isExpanded: true,
        decoration: const InputDecoration(labelText: 'Status'),
        items: [
          for (final s in AttStatus.all)
            DropdownMenuItem(value: s, child: Text('$s  ${AttStatus.label(s)}')),
        ],
        onChanged: (v) => setState(() => _status = v),
      ),
      const SizedBox(height: 12),
      Row(children: [
        Expanded(
            child: _timeField('Check-in', _in, const ValueKey('edit-in'),
                (r) => _in = r)),
        const SizedBox(width: 12),
        Expanded(
            child: _timeField('Check-out', _out, const ValueKey('edit-out'),
                (r) => _out = r)),
      ]),
      SwitchListTile(
        key: const ValueKey('edit-late'),
        contentPadding: EdgeInsets.zero,
        title: const Text('Late mark'),
        value: _late,
        onChanged: (v) => setState(() => _late = v),
      ),
      if (_late)
        TextField(
          controller: _lateMin,
          keyboardType: TextInputType.number,
          decoration: const InputDecoration(labelText: 'Late by (minutes)'),
        ),
      const SizedBox(height: 12),
      TextField(
        key: const ValueKey('edit-note'),
        controller: _note,
        maxLines: 2,
        decoration: const InputDecoration(
            labelText: 'Note (required)',
            hintText: 'Why is this being changed?'),
      ),
      const SizedBox(height: 12),
      Align(
        alignment: Alignment.centerRight,
        child: FilledButton(
          key: const ValueKey('edit-save'),
          onPressed: _busy ? null : _save,
          child: Text(_busy ? 'Saving…' : 'Save'),
        ),
      ),
    ]);
  }
}
