import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/util/dates.dart';
import '../../../core/util/open_link.dart';
import '../data/attendance_models.dart';
import '../data/attendance_repository.dart';
import 'attendance_day_sheet.dart';

/// Lets the user pick a status. Returns null when cancelled.
Future<String?> pickStatus(BuildContext context,
    {required String title, String? current}) {
  return showDialog<String>(
    context: context,
    builder: (_) => SimpleDialog(
      title: Text(title),
      children: [
        for (final s in AttStatus.all)
          SimpleDialogOption(
            key: ValueKey('status-$s'),
            onPressed: () => Navigator.pop(context, s),
            child: Row(children: [
              Container(
                  width: 14,
                  height: 14,
                  decoration: BoxDecoration(
                      color: AttStatus.color(s),
                      borderRadius: BorderRadius.circular(3))),
              const SizedBox(width: 10),
              Expanded(child: Text('$s  ${AttStatus.label(s)}')),
              if (s == current) const Icon(Icons.check, size: 18),
            ]),
          ),
      ],
    ),
  );
}

void _snack(BuildContext context, String msg) =>
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(msg)));

class _DateBar extends StatelessWidget {
  const _DateBar({required this.date, required this.onChanged, this.trailing});
  final DateTime date;
  final ValueChanged<DateTime> onChanged;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.all(12),
        child: Row(children: [
          IconButton(
              tooltip: 'Previous day',
              onPressed: () => onChanged(date.subtract(const Duration(days: 1))),
              icon: const Icon(Icons.chevron_left)),
          TextButton.icon(
            icon: const Icon(Icons.calendar_today_outlined, size: 16),
            label: Text(DateFormat('EEE d MMM yyyy').format(date)),
            onPressed: () async {
              final d = await showDatePicker(
                  context: context,
                  initialDate: date,
                  firstDate: DateTime(2020),
                  lastDate: DateTime(2100));
              if (d != null) onChanged(d);
            },
          ),
          IconButton(
              tooltip: 'Next day',
              onPressed: () => onChanged(date.add(const Duration(days: 1))),
              icon: const Icon(Icons.chevron_right)),
          const Spacer(),
          ?trailing,
        ]),
      );
}

Widget _asyncList(BuildContext context, AsyncValue<List<EmployeeDay>> v,
    Widget Function(EmployeeDay) rowBuilder, VoidCallback retry) {
  return v.when(
    loading: () => const Center(child: CircularProgressIndicator()),
    error: (e, _) => Center(
        child: Column(mainAxisSize: MainAxisSize.min, children: [
      Text(errorMessage(e), style: const TextStyle(color: Brand.danger)),
      TextButton(onPressed: retry, child: const Text('Retry')),
    ])),
    data: (rows) => rows.isEmpty
        ? const Center(child: Text('No employees.'))
        : ListView.separated(
            itemCount: rows.length,
            separatorBuilder: (_, _) => const Divider(height: 1),
            itemBuilder: (_, i) => rowBuilder(rows[i])),
  );
}

Widget _statusPill(String status) => Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
      decoration: BoxDecoration(
        color: AttStatus.color(status).withValues(alpha: 0.18),
        borderRadius: BorderRadius.circular(12),
      ),
      child: Text(
        status == AttStatus.none ? 'No entry' : status,
        style: TextStyle(
            fontSize: 12,
            fontWeight: FontWeight.w700,
            color: status == AttStatus.none
                ? Brand.ink500
                : AttStatus.color(status)),
      ),
    );

/// HR daily marking (AT4 + AT12): set a status per employee, or bulk-mark
/// everyone who has no entry yet.
class DailyMarkingView extends ConsumerStatefulWidget {
  const DailyMarkingView({super.key});

  @override
  ConsumerState<DailyMarkingView> createState() => _DailyMarkingViewState();
}

class _DailyMarkingViewState extends ConsumerState<DailyMarkingView> {
  DateTime _date = DateTime.now();

  Future<void> _mark(EmployeeDay row) async {
    final saved = await showAttendanceDaySheet(context,
        employeeId: row.employee.id,
        employeeName: row.employee.name,
        date: dateKey(_date));
    if (saved == true) ref.invalidate(consoleProvider);
  }

  Future<void> _bulk(List<EmployeeDay> rows) async {
    final pending = rows.where((r) => r.status == AttStatus.none).toList();
    if (pending.isEmpty) {
      _snack(context, 'Everyone already has an entry for this day.');
      return;
    }
    final s = await pickStatus(context,
        title: 'Mark ${pending.length} unmarked employees as');
    if (s == null) return;
    final res = await ref.read(attendanceRepoProvider).bulkSetStatus(
        pending.map((r) => r.employee.id), dateKey(_date), s);
    ref.invalidate(consoleProvider);
    if (mounted) {
      _snack(
          context,
          res.failed.isEmpty
              ? 'Marked ${res.succeeded} employees.'
              : 'Marked ${res.succeeded}, ${res.failed.length} failed.');
    }
  }

  @override
  Widget build(BuildContext context) {
    final key = dateKey(_date);
    final data = ref.watch(consoleProvider(key));
    return Column(children: [
      _DateBar(
        date: _date,
        onChanged: (d) => setState(() => _date = d),
        trailing: FilledButton.tonal(
          onPressed: data.asData == null ? null : () => _bulk(data.asData!.value),
          child: const Text('Bulk mark unmarked'),
        ),
      ),
      const Divider(height: 1),
      Expanded(
        child: _asyncList(
          context,
          data,
          (r) => ListTile(
            key: ValueKey('row-${r.employee.id}'),
            title: Text(r.employee.name),
            subtitle: _RowDetail(row: r),
            trailing: _statusPill(r.status),
            onTap: () => _mark(r),
          ),
          () => ref.invalidate(consoleProvider),
        ),
      ),
    ]);
  }
}

/// In/out times, badges and (admins) map links under a console row.
class _RowDetail extends StatelessWidget {
  const _RowDetail({required this.row});
  final EmployeeDay row;

  @override
  Widget build(BuildContext context) {
    final r = row.record;
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      Text(
          '${row.employee.employeeCode}  In ${timeOf(r?.checkInAt)}  Out ${timeOf(r?.checkOutAt)}'),
      if (r != null &&
          (r.missingCheckout ||
              r.statusOverride ||
              (r.checkInMapsUrl ?? '').isNotEmpty ||
              (r.checkOutMapsUrl ?? '').isNotEmpty))
        Wrap(spacing: 6, runSpacing: 4, children: [
          if (r.missingCheckout)
            const AttendanceBadge('Missing checkout', Brand.danger),
          if (r.statusOverride)
            const AttendanceBadge('Set by admin', Brand.brand600),
          if ((r.checkInMapsUrl ?? '').isNotEmpty)
            _MapChip('In map', r.checkInMapsUrl!),
          if ((r.checkOutMapsUrl ?? '').isNotEmpty)
            _MapChip('Out map', r.checkOutMapsUrl!),
        ]),
    ]);
  }
}

class _MapChip extends StatelessWidget {
  const _MapChip(this.label, this.url);
  final String label;
  final String url;
  @override
  Widget build(BuildContext context) => ActionChip(
        avatar: const Icon(Icons.place_outlined, size: 16),
        label: Text(label),
        tooltip: 'Open in Google Maps',
        visualDensity: VisualDensity.compact,
        onPressed: () => openLink(url),
      );
}

/// Read-only day view of the team (AT15).
class TeamView extends ConsumerStatefulWidget {
  const TeamView({super.key});

  @override
  ConsumerState<TeamView> createState() => _TeamViewState();
}

class _TeamViewState extends ConsumerState<TeamView> {
  DateTime _date = DateTime.now();

  @override
  Widget build(BuildContext context) {
    final data = ref.watch(teamProvider(dateKey(_date)));
    return Column(children: [
      _DateBar(date: _date, onChanged: (d) => setState(() => _date = d)),
      const Divider(height: 1),
      Expanded(
        child: _asyncList(
          context,
          data,
          (r) => ListTile(
            title: Text(r.employee.name),
            subtitle: Text(
                '${r.employee.employeeCode}  In ${timeOf(r.record?.checkInAt)}  Out ${timeOf(r.record?.checkOutAt)}'),
            trailing: _statusPill(r.status),
          ),
          () => ref.invalidate(teamProvider),
        ),
      ),
    ]);
  }
}

/// Monthly grid, employees x days (AT5). Tap a cell to edit its status (AT12);
/// "Bulk mark day" sets a status for every employee with no entry that day.
class MonthlyGridView extends ConsumerStatefulWidget {
  const MonthlyGridView({super.key});

  @override
  ConsumerState<MonthlyGridView> createState() => _MonthlyGridViewState();
}

class _MonthlyGridViewState extends ConsumerState<MonthlyGridView> {
  late DateTime _month;

  @override
  void initState() {
    super.initState();
    final n = DateTime.now();
    _month = DateTime(n.year, n.month);
  }

  YearMonth get _ym => (year: _month.year, month: _month.month);

  String _date(int day) => dateKey(DateTime(_month.year, _month.month, day));

  Future<void> _editCell(MonthlyGrid grid, EmployeeRef e, int day) async {
    final saved = await showAttendanceDaySheet(context,
        employeeId: e.id, employeeName: e.name, date: _date(day));
    if (saved == true) ref.invalidate(monthlyGridProvider);
  }

  Future<void> _bulkDay(MonthlyGrid grid) async {
    final day = await showDialog<int>(
      context: context,
      builder: (_) => SimpleDialog(
        title: const Text('Bulk mark: choose day'),
        children: [
          SizedBox(
            width: 280,
            height: 260,
            child: GridView.count(
              crossAxisCount: 7,
              padding: const EdgeInsets.all(8),
              children: [
                for (var d = 1; d <= grid.daysInMonth; d++)
                  TextButton(
                      key: ValueKey('bulkday-$d'),
                      onPressed: () => Navigator.pop(context, d),
                      child: Text('$d')),
              ],
            ),
          ),
        ],
      ),
    );
    if (day == null || !mounted) return;
    final s = await pickStatus(context, title: 'Mark unmarked on ${_date(day)} as');
    if (s == null) return;
    final ids = [
      for (final e in grid.employees)
        if (grid.statusAt(e.id, _date(day)) == AttStatus.none) e.id
    ];
    final res = await ref
        .read(attendanceRepoProvider)
        .bulkSetStatus(ids, _date(day), s);
    ref.invalidate(monthlyGridProvider);
    if (mounted) {
      _snack(
          context,
          res.failed.isEmpty
              ? 'Marked ${res.succeeded} employees.'
              : 'Marked ${res.succeeded}, ${res.failed.length} failed.');
    }
  }

  @override
  Widget build(BuildContext context) {
    final data = ref.watch(monthlyGridProvider(_ym));
    return Column(children: [
      Padding(
        padding: const EdgeInsets.all(12),
        child: Row(children: [
          IconButton(
              tooltip: 'Previous month',
              onPressed: () => setState(
                  () => _month = DateTime(_month.year, _month.month - 1)),
              icon: const Icon(Icons.chevron_left)),
          Text(DateFormat('MMMM yyyy').format(_month),
              style: Theme.of(context).textTheme.titleMedium),
          IconButton(
              tooltip: 'Next month',
              onPressed: () => setState(
                  () => _month = DateTime(_month.year, _month.month + 1)),
              icon: const Icon(Icons.chevron_right)),
          const Spacer(),
          FilledButton.tonal(
            onPressed:
                data.asData == null ? null : () => _bulkDay(data.asData!.value),
            child: const Text('Bulk mark day'),
          ),
        ]),
      ),
      const Divider(height: 1),
      Expanded(
        child: data.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (e, _) => Center(
              child: Text(errorMessage(e),
                  style: const TextStyle(color: Brand.danger))),
          data: (g) => AttendanceGrid(
              grid: g, onCellTap: (e, day) => _editCell(g, e, day)),
        ),
      ),
    ]);
  }
}

const double _cell = 34;
const double _nameW = 150;

/// Scrollable employees x days table.
class AttendanceGrid extends StatelessWidget {
  const AttendanceGrid({super.key, required this.grid, required this.onCellTap});
  final MonthlyGrid grid;
  final void Function(EmployeeRef employee, int day) onCellTap;

  @override
  Widget build(BuildContext context) {
    if (grid.employees.isEmpty) {
      return const Center(child: Text('No employees.'));
    }
    final days = grid.daysInMonth;
    return SingleChildScrollView(
      child: SingleChildScrollView(
        scrollDirection: Axis.horizontal,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(children: [
              const SizedBox(
                  width: _nameW,
                  height: _cell,
                  child: Padding(
                      padding: EdgeInsets.only(left: 8),
                      child: Align(
                          alignment: Alignment.centerLeft,
                          child: Text('Employee',
                              style: TextStyle(fontWeight: FontWeight.w600))))),
              for (var d = 1; d <= days; d++)
                SizedBox(
                    // Same footprint as a _GridCell (width + 1px margin each side), so day numbers stay over their cells.
                    width: _cell + 2,
                    height: _cell,
                    child: Center(
                        child: Text('$d',
                            style: const TextStyle(
                                fontSize: 11, fontWeight: FontWeight.w600)))),
            ]),
            for (final e in grid.employees)
              Row(children: [
                SizedBox(
                  width: _nameW,
                  height: _cell,
                  child: Padding(
                    padding: const EdgeInsets.only(left: 8),
                    child: Align(
                      alignment: Alignment.centerLeft,
                      child: Text(e.name,
                          overflow: TextOverflow.ellipsis,
                          style: const TextStyle(fontSize: 12)),
                    ),
                  ),
                ),
                for (var d = 1; d <= days; d++)
                  _GridCell(
                    key: ValueKey('cell-${e.id}-$d'),
                    status: grid.statusAt(
                        e.id,
                        dateKey(DateTime(grid.year, grid.month, d))),
                    onTap: () => onCellTap(e, d),
                  ),
              ]),
          ],
        ),
      ),
    );
  }
}

class _GridCell extends StatelessWidget {
  const _GridCell({super.key, required this.status, required this.onTap});
  final String status;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final has = status != AttStatus.none;
    return InkWell(
      onTap: onTap,
      child: Container(
        width: _cell,
        height: _cell,
        margin: const EdgeInsets.all(1),
        alignment: Alignment.center,
        decoration: BoxDecoration(
          color: has
              ? AttStatus.color(status).withValues(alpha: 0.2)
              : Brand.ink100,
          borderRadius: BorderRadius.circular(4),
        ),
        child: Text(has ? status : '',
            style: TextStyle(
                fontSize: 10,
                fontWeight: FontWeight.w700,
                color: AttStatus.color(status))),
      ),
    );
  }
}
