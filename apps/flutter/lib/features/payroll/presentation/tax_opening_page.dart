import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/util/format.dart';
import '../../../core/widgets/page_parts.dart';
import '../data/payroll_models.dart';
import '../data/payroll_repository.dart';

/// Parses pasted "Employee ID, Taxable gross, TDS, PT" lines (comma or tab
/// separated, header row optional) into API rows.
List<Map<String, dynamic>> parseOpeningRows(String text) {
  final out = <Map<String, dynamic>>[];
  for (final raw in text.split(RegExp(r'\r?\n'))) {
    final line = raw.trim();
    if (line.isEmpty) continue;
    final cols = line
        .split(RegExp(r'\t|,(?=(?:[^"]*"[^"]*")*[^"]*$)'))
        .map((c) => c.replaceAll('"', '').trim())
        .toList();
    if (RegExp('employee', caseSensitive: false).hasMatch(cols.first)) continue;
    num n(int i) => i < cols.length
        ? num.tryParse(cols[i].replaceAll(RegExp(r'[,\s₹]'), '')) ?? 0
        : 0;
    out.add({
      'employeeCode': cols.first,
      'taxableGross': n(1),
      'tdsDeducted': n(2),
      'professionalTax': n(3),
    });
  }
  return out;
}

class TaxOpeningPage extends ConsumerStatefulWidget {
  const TaxOpeningPage({super.key});

  @override
  ConsumerState<TaxOpeningPage> createState() => _TaxOpeningPageState();
}

class _TaxOpeningPageState extends ConsumerState<TaxOpeningPage> {
  late final _fy = TextEditingController(
      text: financialYearOf(DateTime.now().year, DateTime.now().month));
  final _source = TextEditingController();
  final _rows = TextEditingController();
  TaxOpeningResult? _check;
  bool _busy = false;
  String _loadedFy = '';

  @override
  void initState() {
    super.initState();
    _loadedFy = _fy.text;
  }

  @override
  void dispose() {
    _fy.dispose();
    _source.dispose();
    _rows.dispose();
    super.dispose();
  }

  Future<void> _submit(bool dryRun) async {
    setState(() => _busy = true);
    try {
      final r = await ref.read(payrollRepoProvider).saveTaxOpening(
            fy: _fy.text.trim(),
            source: _source.text.trim(),
            rows: parseOpeningRows(_rows.text),
            dryRun: dryRun,
          );
      setState(() => _check = r);
      if (r.saved) {
        _rows.clear();
        ref.invalidate(taxOpeningProvider(_fy.text.trim()));
        if (mounted) {
          showSnack(context,
              'Saved ${r.valid} opening balance(s) for FY ${_fy.text.trim()}.');
        }
      }
    } catch (e) {
      if (mounted) showSnack(context, errorMessage(e), error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _delete(TaxOpeningRow r) async {
    try {
      await ref.read(payrollRepoProvider).deleteTaxOpening(r.id);
      ref.invalidate(taxOpeningProvider(_loadedFy));
    } catch (e) {
      if (mounted) showSnack(context, errorMessage(e), error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final saved = ref.watch(taxOpeningProvider(_loadedFy));
    final check = _check;
    final hasRows = _rows.text.trim().isNotEmpty;
    return PageBody(maxWidth: 1000, children: [
      Row(children: [
        IconButton(
            tooltip: 'Back to payroll',
            onPressed: () => context.go('/payroll'),
            icon: const Icon(Icons.arrow_back)),
        Expanded(
            child: Text('TDS opening balances',
                style: Theme.of(context).textTheme.headlineSmall)),
      ]),
      const SizedBox(height: 8),
      SectionCard(
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          const Text(
              'Salary paid and TDS deducted earlier this financial year, before '
              'payroll ran in this system. Enter only months not processed here, '
              'verified by your CA.'),
          const SizedBox(height: 12),
          Wrap(spacing: 12, runSpacing: 12, children: [
            SizedBox(
              width: 160,
              child: TextField(
                controller: _fy,
                decoration: const InputDecoration(
                    labelText: 'Financial year', hintText: '2026-27'),
                onSubmitted: (v) => setState(() => _loadedFy = v.trim()),
                onEditingComplete: () =>
                    setState(() => _loadedFy = _fy.text.trim()),
              ),
            ),
            SizedBox(
              width: 360,
              child: TextField(
                controller: _source,
                decoration: const InputDecoration(
                    labelText: 'Source of the figures',
                    hintText: 'Apr–Nov old payroll, CA-verified'),
              ),
            ),
          ]),
          const SizedBox(height: 12),
          TextField(
            controller: _rows,
            minLines: 5,
            maxLines: 10,
            onChanged: (_) => setState(() => _check = null),
            decoration: const InputDecoration(
              labelText: 'Rows: Employee ID, Taxable gross, TDS deducted, PT',
              hintText: 'EITF014, 1200000, 90000, 1600',
              alignLabelWithHint: true,
            ),
          ),
          const SizedBox(height: 12),
          Wrap(spacing: 8, children: [
            OutlinedButton(
                onPressed: _busy || !hasRows ? null : () => _submit(true),
                child: const Text('Validate')),
            FilledButton(
                onPressed: _busy ||
                        !hasRows ||
                        check == null ||
                        check.errorCount > 0 ||
                        check.saved
                    ? null
                    : () => _submit(false),
                child: const Text('Save')),
          ]),
          if (check != null && !check.saved) ...[
            const SizedBox(height: 12),
            Text('${check.valid} valid, ${check.errorCount} with errors.'
                '${check.approvedRunsThisFy > 0 ? ' Note: ${check.approvedRunsThisFy} payroll run(s) of this FY are already approved; do not include those months.' : ''}'),
            for (final e in check.errors) Text('• $e'),
            if (check.errorCount == 0) const Text('All rows are valid. Click Save.'),
          ],
        ]),
      ),
      SectionCard(
        title: 'Saved for FY $_loadedFy',
        child: saved.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (e, _) => ErrorView(
              error: e,
              onRetry: () => ref.invalidate(taxOpeningProvider(_loadedFy))),
          data: (rows) => rows.isEmpty
              ? const Text('Nothing saved yet.')
              : SingleChildScrollView(
                  scrollDirection: Axis.horizontal,
                  child: DataTable(columns: const [
                    DataColumn(label: Text('Employee')),
                    DataColumn(label: Text('Taxable gross'), numeric: true),
                    DataColumn(label: Text('TDS'), numeric: true),
                    DataColumn(label: Text('PT'), numeric: true),
                    DataColumn(label: Text('Source')),
                    DataColumn(label: Text('')),
                  ], rows: [
                    for (final r in rows)
                      DataRow(cells: [
                        DataCell(Text('${r.employeeCode} ${r.name}')),
                        DataCell(Text(inr(r.taxableGross))),
                        DataCell(Text(inr(r.tdsDeducted))),
                        DataCell(Text(inr(r.professionalTax))),
                        DataCell(Text(r.source ?? '')),
                        DataCell(IconButton(
                            tooltip: 'Delete',
                            onPressed: () => _delete(r),
                            icon: const Icon(Icons.delete_outline))),
                      ]),
                  ]),
                ),
        ),
      ),
    ]);
  }
}
