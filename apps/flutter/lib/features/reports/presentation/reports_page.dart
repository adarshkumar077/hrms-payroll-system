import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/api/session.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/util/download_action.dart';
import '../../../core/util/format.dart';
import '../../../core/widgets/page_parts.dart';
import '../../auth/data/auth_controller.dart';
import '../data/reports_repository.dart';
import 'attendance_reports_view.dart';

const _moneyColumn = r'(gross|net|pay|amount|salary|ctc|cost|balance|deduction|^pf|tds|esi|tax|deposit|outstanding|emiAmount|loan)';

String humanize(String key) {
  final spaced = key.replaceAllMapped(
      RegExp(r'([a-z0-9])([A-Z])'), (m) => '${m[1]} ${m[2]}');
  return spaced.isEmpty
      ? key
      : '${spaced[0].toUpperCase()}${spaced.substring(1)}';
}

String formatCell(String column, Object? v, {String? type}) {
  if (type == 'money') return v is num ? inr(v) : (v == null ? '—' : '$v');
  if (v == null) {
    // Missing money is a dash, never ₹0.
    return RegExp(_moneyColumn, caseSensitive: false).hasMatch(column) ? '—' : '';
  }
  if (v is num && RegExp(_moneyColumn, caseSensitive: false).hasMatch(column)) {
    return inr(v);
  }
  if (v is String && v.length >= 10 && RegExp(r'^\d{4}-\d\d-\d\dT').hasMatch(v)) {
    return fmtDate(DateTime.tryParse(v));
  }
  if (v is Map || v is List) return v.toString();
  return '$v';
}

/// Reports hub: attendance & payroll reports plus the general catalogue.
class ReportsPage extends StatelessWidget {
  const ReportsPage({super.key});

  @override
  Widget build(BuildContext context) => const DefaultTabController(
        length: 2,
        child: Column(children: [
          TabBar(
            isScrollable: true,
            tabAlignment: TabAlignment.start,
            tabs: [Tab(text: 'Attendance & payroll'), Tab(text: 'Other reports')],
          ),
          Expanded(
              child: TabBarView(
                  children: [AttendanceReportsView(), GeneralReportsView()])),
        ]),
      );
}

class GeneralReportsView extends ConsumerStatefulWidget {
  const GeneralReportsView({super.key});

  @override
  ConsumerState<GeneralReportsView> createState() => _ReportsPageState();
}

class _ReportsPageState extends ConsumerState<GeneralReportsView> {
  late int _year = DateTime.now().year;
  late int _month = DateTime.now().month;
  final _employee = TextEditingController();
  final _department = TextEditingController();
  ReportDef? _active;
  String? _busy;

  @override
  void dispose() {
    _employee.dispose();
    _department.dispose();
    super.dispose();
  }

  ReportQuery? get _query => _active == null
      ? null
      : (base: _active!.base, kind: _active!.kind, year: _year, month: _month);

  Future<void> _download(String format) async {
    final a = _active!;
    setState(() => _busy = format);
    await runDownload(
        context,
        () => ref
            .read(reportsRepoProvider)
            .export(a.base, a.kind, format, year: _year, month: _month));
    if (mounted) setState(() => _busy = null);
  }

  Future<void> _email() async {
    final a = _active!;
    setState(() => _busy = 'email');
    try {
      final to = await ref
          .read(reportsRepoProvider)
          .email(a.base, a.kind, year: _year, month: _month);
      if (mounted) showSnack(context, 'Report emailed to ${to ?? 'your address'}');
    } catch (e) {
      if (mounted) showSnack(context, errorMessage(e), error: true);
    }
    if (mounted) setState(() => _busy = null);
  }

  List<Map<String, dynamic>> _filter(List<Map<String, dynamic>> rows) {
    final emp = _employee.text.trim().toLowerCase();
    final dep = _department.text.trim().toLowerCase();
    return rows.where((r) {
      if (emp.isNotEmpty) {
        final hay = '${r['name'] ?? r['employeeName'] ?? ''} ${r['employeeCode'] ?? r['code'] ?? ''}'
            .toLowerCase();
        if (!hay.contains(emp)) return false;
      }
      if (dep.isNotEmpty &&
          !'${r['department'] ?? r['dept'] ?? ''}'.toLowerCase().contains(dep)) {
        return false;
      }
      return true;
    }).toList();
  }

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(authControllerProvider).user;
    final canEmail =
        user?.hasAnyRole(const [Roles.superAdmin, Roles.hr]) ?? false;
    final years = List.generate(6, (i) => DateTime.now().year + 1 - i);
    final q = _query;

    Widget catalog(ReportBase base) => Wrap(spacing: 8, runSpacing: 8, children: [
          for (final d in reportCatalog.where((d) => d.base == base))
            ChoiceChip(
              key: Key('report-${d.key}'),
              label: Text(d.label),
              selected: _active?.key == d.key,
              onSelected: (_) => setState(() => _active = d),
            ),
        ]);

    return PageBody(children: [
      SectionCard(
        title: 'Filters',
        child: Wrap(spacing: 12, runSpacing: 12, children: [
          SizedBox(
            width: 140,
            child: DropdownButtonFormField<int>(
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
            width: 110,
            child: DropdownButtonFormField<int>(
              initialValue: _year,
              decoration: const InputDecoration(labelText: 'Year'),
              items: [
                for (final y in years)
                  DropdownMenuItem(value: y, child: Text('$y')),
              ],
              onChanged: (v) => setState(() => _year = v ?? _year),
            ),
          ),
          SizedBox(
            width: 180,
            child: TextField(
              controller: _department,
              decoration: const InputDecoration(labelText: 'Department'),
              onChanged: (_) => setState(() {}),
            ),
          ),
          SizedBox(
            width: 180,
            child: TextField(
              controller: _employee,
              decoration:
                  const InputDecoration(labelText: 'Employee name / code'),
              onChanged: (_) => setState(() {}),
            ),
          ),
        ]),
      ),
      SectionCard(
        title: 'Reports',
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          catalog(ReportBase.reports),
          const SizedBox(height: 16),
          Text('Balance sheets', style: Theme.of(context).textTheme.titleSmall),
          const SizedBox(height: 8),
          catalog(ReportBase.balanceSheets),
        ]),
      ),
      if (q != null)
        SectionCard(
          title: '${_active!.base.label}: ${_active!.label}',
          trailing: Wrap(spacing: 8, children: [
            OutlinedButton(
                onPressed: _busy != null ? null : () => _download('csv'),
                child: Text(_busy == 'csv' ? '…' : 'CSV')),
            OutlinedButton(
                onPressed: _busy != null ? null : () => _download('excel'),
                child: Text(_busy == 'excel' ? '…' : 'Excel')),
            OutlinedButton(
                onPressed: _busy != null ? null : () => _download('pdf'),
                child: Text(_busy == 'pdf' ? '…' : 'Print view')),
            if (canEmail)
              OutlinedButton(
                  onPressed: _busy != null ? null : _email,
                  child: Text(_busy == 'email' ? '…' : 'Email to me')),
          ]),
          child: ref.watch(reportDataProvider(q)).when(
                loading: () => const Padding(
                    padding: EdgeInsets.all(24),
                    child: Center(child: CircularProgressIndicator())),
                error: (e, _) => ErrorView(
                    error: e,
                    onRetry: () => ref.invalidate(reportDataProvider(q))),
                data: (d) => ReportTable(
                    data: d, rows: _filter(d.rows)),
              ),
        ),
    ]);
  }
}

class ReportTable extends StatelessWidget {
  const ReportTable({super.key, required this.data, required this.rows, this.limit = 200});
  final ReportData data;
  final List<Map<String, dynamic>> rows;
  final int limit;

  @override
  Widget build(BuildContext context) {
    final cols = data.columns;
    final t = Theme.of(context).textTheme;
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      if (data.note != null)
        Padding(
          padding: const EdgeInsets.only(bottom: 8),
          child: Text(data.note!, style: t.bodySmall?.copyWith(color: Brand.ink500)),
        ),
      if (rows.isEmpty)
        Text(data.rows.isEmpty ? 'No rows.' : 'No rows match the filters.')
      else
        SingleChildScrollView(
          scrollDirection: Axis.horizontal,
          child: DataTable(
            headingRowHeight: 40,
            dataRowMinHeight: 36,
            dataRowMaxHeight: 48,
            columns: [
              for (final c in cols)
                DataColumn(label: Text(data.columnLabels.containsKey(c) ? data.labelFor(c) : humanize(c))),
            ],
            rows: [
              for (final r in rows.take(limit))
                DataRow(cells: [
                  for (final c in cols) DataCell(Text(formatCell(c, r[c], type: data.columnTypes[c]))),
                ]),
              if (data.totals != null)
                DataRow(cells: [
                  for (var i = 0; i < cols.length; i++)
                    DataCell(Text(
                      i == 0 && data.totals![cols[i]] == null ? 'TOTAL' : (data.totals!.containsKey(cols[i]) ? formatCell(cols[i], data.totals![cols[i]], type: data.columnTypes[cols[i]]) : ''),
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    )),
                ]),
            ],
          ),
        ),
      if (rows.length > limit)
        Padding(
          padding: const EdgeInsets.only(top: 8),
          child: Text(
              'Showing first $limit of ${rows.length} rows. Use an export for the full set.',
              style: t.bodySmall?.copyWith(color: Brand.ink500)),
        ),
    ]);
  }
}
