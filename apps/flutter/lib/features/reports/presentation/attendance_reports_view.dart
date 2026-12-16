import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/util/dates.dart';
import '../../../core/util/download_action.dart';
import '../../../core/util/format.dart';
import '../../../core/widgets/page_parts.dart';
import '../../attendance/data/attendance_repository.dart';
import '../data/reports_repository.dart';
import 'reports_page.dart' show ReportTable;

/// Attendance & payroll reports: pick a kind, a month or date range and an
/// optional employee; preview the table; download Excel or PDF.
class AttendanceReportsView extends ConsumerStatefulWidget {
  const AttendanceReportsView({super.key});

  @override
  ConsumerState<AttendanceReportsView> createState() =>
      _AttendanceReportsViewState();
}

class _AttendanceReportsViewState extends ConsumerState<AttendanceReportsView> {
  String _kind = attendanceReportKinds.first.$1;
  late int _year = DateTime.now().year;
  late int _month = DateTime.now().month;
  bool _range = false;
  DateTime? _from;
  DateTime? _to;
  String? _employeeId;
  String? _busy;

  AttendanceReportQuery get _query => AttendanceReportQuery(
        kind: _kind,
        year: _year,
        month: _month,
        useRange: _range,
        from: _from == null ? null : dateKey(_from!),
        to: _to == null ? null : dateKey(_to!),
        employeeId: _employeeId,
      );

  bool get _rangeReady => !_range || (_from != null && _to != null);

  Future<void> _pickDate(bool from) async {
    final now = DateTime.now();
    final d = await showDatePicker(
        context: context,
        initialDate: (from ? _from : _to) ?? now,
        firstDate: DateTime(2020),
        lastDate: DateTime(2100));
    if (d != null) setState(() => from ? _from = d : _to = d);
  }

  Future<void> _download(String format) async {
    setState(() => _busy = format);
    await runDownload(context,
        () => ref.read(reportsRepoProvider).exportAttendance(_query, format));
    if (mounted) setState(() => _busy = null);
  }

  @override
  Widget build(BuildContext context) {
    final years = List.generate(6, (i) => DateTime.now().year + 1 - i);
    final employees = ref.watch(employeeOptionsProvider);
    final annual = _kind == 'annual';
    return PageBody(children: [
      SectionCard(
        title: 'Attendance & payroll reports',
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Wrap(spacing: 8, runSpacing: 8, children: [
            for (final (k, label) in attendanceReportKinds)
              ChoiceChip(
                key: Key('att-report-$k'),
                label: Text(label),
                selected: _kind == k,
                onSelected: (_) => setState(() => _kind = k),
              ),
          ]),
          const SizedBox(height: 16),
          Wrap(spacing: 12, runSpacing: 12, crossAxisAlignment: WrapCrossAlignment.center, children: [
            if (!annual)
              SegmentedButton<bool>(
                segments: const [
                  ButtonSegment(value: false, label: Text('Month')),
                  ButtonSegment(value: true, label: Text('Date range')),
                ],
                selected: {_range},
                onSelectionChanged: (s) => setState(() => _range = s.first),
              ),
            if (annual || !_range) ...[
              if (!annual)
                SizedBox(
                  width: 170,
                  child: DropdownButtonFormField<int>(
                    isExpanded: true,
                    initialValue: _month,
                    decoration: const InputDecoration(labelText: 'Month'),
                    items: [
                      for (var m = 1; m <= 12; m++)
                        DropdownMenuItem(value: m, child: Text(monthNames[m])),
                    ],
                    onChanged: (v) => setState(() => _month = v ?? _month),
                  ),
                ),
              SizedBox(
                width: 120,
                child: DropdownButtonFormField<int>(
                  isExpanded: true,
                  initialValue: _year,
                  decoration: const InputDecoration(labelText: 'Year'),
                  items: [
                    for (final y in years)
                      DropdownMenuItem(value: y, child: Text('$y')),
                  ],
                  onChanged: (v) => setState(() => _year = v ?? _year),
                ),
              ),
            ] else ...[
              OutlinedButton.icon(
                key: const Key('att-report-from'),
                icon: const Icon(Icons.event, size: 18),
                label: Text(_from == null ? 'From date' : dateKey(_from!)),
                onPressed: () => _pickDate(true),
              ),
              OutlinedButton.icon(
                key: const Key('att-report-to'),
                icon: const Icon(Icons.event, size: 18),
                label: Text(_to == null ? 'To date' : dateKey(_to!)),
                onPressed: () => _pickDate(false),
              ),
            ],
            SizedBox(
              width: 260,
              child: DropdownButtonFormField<String?>(
                key: const Key('att-report-employee'),
                initialValue: employees.asData?.value.any((e) => e.id == _employeeId) == true
                    ? _employeeId
                    : null,
                isExpanded: true,
                decoration: const InputDecoration(labelText: 'Employee (optional)'),
                items: [
                  const DropdownMenuItem<String?>(value: null, child: Text('All employees')),
                  for (final e in employees.asData?.value ?? const [])
                    DropdownMenuItem<String?>(
                        value: e.id,
                        child: Text('${e.name} (${e.employeeCode})',
                            overflow: TextOverflow.ellipsis)),
                ],
                onChanged: (v) => setState(() => _employeeId = v),
              ),
            ),
          ]),
        ]),
      ),
      if (!_rangeReady)
        const InfoBanner('Choose both a From and a To date.')
      else
        SectionCard(
          title: attendanceReportKinds.firstWhere((k) => k.$1 == _kind).$2,
          trailing: Wrap(spacing: 8, children: [
            OutlinedButton.icon(
              key: const Key('att-report-excel'),
              icon: const Icon(Icons.table_chart_outlined, size: 18),
              onPressed: _busy != null ? null : () => _download('excel'),
              label: Text(_busy == 'excel' ? '…' : 'Download Excel'),
            ),
            OutlinedButton.icon(
              key: const Key('att-report-pdf'),
              icon: const Icon(Icons.picture_as_pdf_outlined, size: 18),
              onPressed: _busy != null ? null : () => _download('pdf'),
              label: Text(_busy == 'pdf' ? '…' : 'Download PDF'),
            ),
          ]),
          child: ref.watch(attendanceReportProvider(_query)).when(
                loading: () => const Padding(
                    padding: EdgeInsets.all(24),
                    child: Center(child: CircularProgressIndicator())),
                error: (e, _) => ErrorView(
                    error: e,
                    onRetry: () =>
                        ref.invalidate(attendanceReportProvider(_query))),
                data: (d) => ReportTable(data: d, rows: d.rows),
              ),
        ),
      const Text(
        'Overtime is shown for information only; it is not paid.',
        style: TextStyle(color: Brand.ink500),
      ),
    ]);
  }
}
