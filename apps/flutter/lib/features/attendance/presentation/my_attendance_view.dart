import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/util/dates.dart';
import '../data/attendance_models.dart';
import '../data/attendance_repository.dart';
import '../data/device_capture.dart';
import 'attendance_calendar.dart';

class MyAttendanceView extends ConsumerStatefulWidget {
  const MyAttendanceView({super.key});

  @override
  ConsumerState<MyAttendanceView> createState() => _MyAttendanceViewState();
}

class _MyAttendanceViewState extends ConsumerState<MyAttendanceView> {
  late DateTime _month;

  @override
  void initState() {
    super.initState();
    final n = DateTime.now();
    _month = DateTime(n.year, n.month);
  }

  YearMonth get _ym => (year: _month.year, month: _month.month);

  void _shift(int delta) =>
      setState(() => _month = DateTime(_month.year, _month.month + delta));

  @override
  Widget build(BuildContext context) {
    final cal = ref.watch(myCalendarProvider(_ym));
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        _PunchCard(
          today: cal.asData?.value.today,
          onDone: () => ref.invalidate(myCalendarProvider),
        ),
        const SizedBox(height: 16),
        Row(
          children: [
            IconButton(
                tooltip: 'Previous month',
                onPressed: () => _shift(-1),
                icon: const Icon(Icons.chevron_left)),
            Expanded(
              child: Center(
                child: Text(DateFormat('MMMM yyyy').format(_month),
                    style: Theme.of(context).textTheme.titleMedium),
              ),
            ),
            IconButton(
                tooltip: 'Next month',
                onPressed: () => _shift(1),
                icon: const Icon(Icons.chevron_right)),
          ],
        ),
        cal.when(
          loading: () => const Padding(
              padding: EdgeInsets.all(32),
              child: Center(child: CircularProgressIndicator())),
          error: (e, _) => _ErrorBox(
              message: errorMessage(e),
              onRetry: () => ref.invalidate(myCalendarProvider)),
          data: (c) => Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              AttendanceCalendar(
                  days: c.days, onTapDay: (d) => _showDay(context, d)),
              const SizedBox(height: 12),
              const StatusLegend(),
              const SizedBox(height: 16),
              AttendanceSummary(summary: c.summary),
              if (c.incentive != null) ...[
                const SizedBox(height: 12),
                IncentiveCard(info: c.incentive!),
              ],
            ],
          ),
        ),
      ],
    );
  }

  void _showDay(BuildContext context, CalendarDay d) {
    showDialog<void>(
      context: context,
      builder: (_) => AlertDialog(
        title: Text(d.date),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text('Status: ${AttStatus.label(d.status)}'),
            if (d.holidayName != null) Text('Holiday: ${d.holidayName}'),
            Text('In: ${timeOf(d.checkInAt)}   Out: ${timeOf(d.checkOutAt)}'),
            Text('Worked: ${minutesLabel(d.workMinutes)}'),
            if ((d.remarks ?? '').isNotEmpty) Text('Remarks: ${d.remarks}'),
          ],
        ),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context),
              child: const Text('Close')),
        ],
      ),
    );
  }
}

class _ErrorBox extends StatelessWidget {
  const _ErrorBox({required this.message, required this.onRetry});
  final String message;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.all(24),
        child: Column(children: [
          Text(message, style: const TextStyle(color: Brand.danger)),
          TextButton(onPressed: onRetry, child: const Text('Retry')),
        ]),
      );
}

class AttendanceSummary extends StatelessWidget {
  const AttendanceSummary({super.key, required this.summary});
  final Map<String, num> summary;

  static const _items = [
    ('present', 'Present'),
    ('absent', 'Absent'),
    ('late', 'Late'),
    ('halfDays', 'Half days'),
    ('paidLeaves', 'Paid leaves'),
    ('wfh', 'WFH'),
    ('od', 'On duty'),
    ('ulob', 'ULOB'),
    ('holidays', 'Holidays'),
    ('weekOffs', 'Week offs'),
    ('totalWorkingDays', 'Working days'),
  ];

  @override
  Widget build(BuildContext context) => Wrap(
        spacing: 8,
        runSpacing: 8,
        children: [
          for (final (k, label) in _items)
            if (summary.containsKey(k))
              Container(
                width: 104,
                padding: const EdgeInsets.all(10),
                decoration: BoxDecoration(
                  border: Border.all(color: Brand.ink200),
                  borderRadius: BorderRadius.circular(10),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('${summary[k]}',
                        style: Theme.of(context).textTheme.titleLarge),
                    Text(label,
                        style: Theme.of(context)
                            .textTheme
                            .bodySmall
                            ?.copyWith(color: Brand.ink500)),
                  ],
                ),
              ),
        ],
      );
}

class IncentiveCard extends StatelessWidget {
  const IncentiveCard({super.key, required this.info});
  final IncentiveInfo info;

  @override
  Widget build(BuildContext context) {
    if (!info.enabled) return const SizedBox.shrink();
    final ok = info.eligible;
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: ok ? const Color(0xFFECFDF5) : const Color(0xFFFFFBEB),
        borderRadius: BorderRadius.circular(10),
      ),
      child: Row(children: [
        Icon(ok ? Icons.emoji_events_outlined : Icons.info_outline,
            color: ok ? Brand.success : Brand.warning),
        const SizedBox(width: 10),
        Expanded(
          child: Text(
            ok
                ? 'Attendance incentive: eligible (INR ${info.amount}). '
                    'Late marks ${info.currentLateMarks} of ${info.maxLateMarks} allowed.'
                : 'Attendance incentive: not eligible this cycle. '
                    'Late marks ${info.currentLateMarks}, limit ${info.maxLateMarks}.',
          ),
        ),
      ]),
    );
  }
}

/// Punch in/out with selfie + GPS (mobile: native camera/GPS; web: browser
/// camera/geolocation with a file chooser fallback).
class _PunchCard extends ConsumerStatefulWidget {
  const _PunchCard({required this.today, required this.onDone});
  final CalendarDay? today;
  final VoidCallback onDone;

  @override
  ConsumerState<_PunchCard> createState() => _PunchCardState();
}

class _PunchCardState extends ConsumerState<_PunchCard> {
  bool _busy = false;
  String? _error;
  String? _ok;

  String get _punchType {
    final t = widget.today;
    return (t?.checkInAt != null && t?.checkOutAt == null) ? 'OUT' : 'IN';
  }

  Future<void> _punch() async {
    setState(() {
      _busy = true;
      _error = null;
      _ok = null;
    });
    final type = _punchType;
    try {
      final cap = ref.read(deviceCaptureProvider);
      final selfie = await cap.takeSelfie();
      if (selfie == null) {
        setState(() => _error = 'A selfie is required to mark attendance.');
        return;
      }
      final fix = await cap.locate();
      await ref.read(attendanceRepoProvider).punch(PunchRequest(
            punchType: type,
            selfieDataUrl: selfie,
            latitude: fix.latitude,
            longitude: fix.longitude,
            accuracyM: fix.accuracyM,
            address:
                'Lat ${fix.latitude.toStringAsFixed(5)}, Lng ${fix.longitude.toStringAsFixed(5)}',
          ));
      setState(() => _ok = type == 'IN' ? 'Checked in.' : 'Checked out.');
      widget.onDone();
    } on CaptureException catch (e) {
      setState(() => _error = e.message);
    } catch (e) {
      setState(() => _error = errorMessage(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final t = widget.today;
    final done = t?.checkInAt != null && t?.checkOutAt != null;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text("Today, ${DateFormat('EEE d MMM').format(DateTime.now())}",
                style: Theme.of(context).textTheme.titleMedium),
            const SizedBox(height: 4),
            Text('In ${timeOf(t?.checkInAt)}   Out ${timeOf(t?.checkOutAt)}'),
            const SizedBox(height: 12),
            FilledButton.icon(
              onPressed: _busy || done ? null : _punch,
              icon: _busy
                  ? const SizedBox(
                      width: 16,
                      height: 16,
                      child: CircularProgressIndicator(strokeWidth: 2))
                  : const Icon(Icons.camera_alt_outlined),
              label: Text(done
                  ? 'Done for today'
                  : _punchType == 'IN'
                      ? 'Punch in (selfie + location)'
                      : 'Punch out (selfie + location)'),
            ),
            if (_error != null)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Text(_error!, style: const TextStyle(color: Brand.danger)),
              ),
            if (_ok != null)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Text(_ok!, style: const TextStyle(color: Brand.success)),
              ),
          ],
        ),
      ),
    );
  }
}
