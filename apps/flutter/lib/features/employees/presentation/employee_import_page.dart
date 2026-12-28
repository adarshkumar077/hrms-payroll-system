import 'dart:convert';
import 'dart:typed_data';

import 'package:file_picker/file_picker.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/files/file_saver.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/async_body.dart';
import '../../auth/data/auth_controller.dart';
import '../data/employees_repository.dart';

/// Spreadsheet-safe CSV cell (neutralises formula prefixes).
String csvCell(Object? v) {
  var s = '${v ?? ''}';
  if (RegExp(r'^[=+\-@\t\r]').hasMatch(s)) s = "'$s";
  return '"${s.replaceAll('"', '""')}"';
}

String buildErrorReportCsv(ImportPreview p) {
  final lines = [
    ['Row', 'Employee ID', 'Status', 'Field', 'Problem'].map(csvCell).join(',')
  ];
  for (final r in p.rows) {
    if (r.status == 'error') {
      for (final e in r.errors) {
        lines.add([r.row, r.employeeCode, 'error', e.field, e.message]
            .map(csvCell)
            .join(','));
      }
    }
    if (r.status == 'exists') {
      lines.add([
        r.row,
        r.employeeCode,
        'skipped',
        'Employee ID',
        'Already exists - will not be changed'
      ].map(csvCell).join(','));
    }
  }
  return '﻿${lines.join('\r\n')}';
}

class EmployeeImportPage extends ConsumerStatefulWidget {
  const EmployeeImportPage({super.key});

  @override
  ConsumerState<EmployeeImportPage> createState() => _EmployeeImportPageState();
}

class _EmployeeImportPageState extends ConsumerState<EmployeeImportPage> {
  PlatformFile? _file;
  Uint8List? _bytes;
  ImportPreview? _preview;
  Json? _result;
  bool _backup = false;
  bool _busy = false;
  String? _error;
  String _filter = 'all';

  Future<void> _template() async {
    try {
      final bytes = await ref.read(employeesRepoProvider).downloadImportTemplate();
      final msg = await saveAndShareFile('eitf-employee-import-template.xlsx', bytes,
          mimeType:
              'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
      if (mounted) toast(context, msg);
    } catch (e) {
      if (mounted) setState(() => _error = errorMessage(e));
    }
  }

  Future<void> _pick() async {
    final f = await FilePicker.pickFile(
      type: FileType.custom,
      allowedExtensions: const ['xlsx', 'csv'],
    );
    if (f == null) return;
    final bytes = await f.xFile.readAsBytes();
    if (!mounted) return;
    setState(() {
      _file = f;
      _bytes = bytes;
      _preview = null;
      _result = null;
      _error = null;
      _backup = false;
    });
  }

  Future<void> _runPreview() async {
    final f = _file, bytes = _bytes;
    if (f == null || bytes == null) return;
    setState(() {
      _busy = true;
      _error = null;
      _preview = null;
      _result = null;
    });
    try {
      final p = await ref.read(employeesRepoProvider).importPreview(bytes, f.name);
      if (mounted) setState(() => _preview = p);
    } catch (e) {
      if (mounted) setState(() => _error = errorMessage(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _commit() async {
    final f = _file, bytes = _bytes, p = _preview;
    if (f == null || bytes == null || p == null || !_backup) return;
    final ok = await confirmDialog(
      context,
      'Import employees',
      'Create ${p.ready} new employee record(s) with login accounts? Existing employees will not be changed.',
      action: 'Import',
    );
    if (!ok) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final r = await ref
          .read(employeesRepoProvider)
          .importCommit(bytes, f.name, p.jobId);
      ref.invalidate(employeesListProvider);
      if (mounted) {
        setState(() {
          _result = r;
          _preview = null;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = errorMessage(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _errorReport() async {
    final p = _preview;
    if (p == null) return;
    final msg = await saveAndShareFile(
        'employee-import-errors.csv', utf8.encode(buildErrorReportCsv(p)),
        mimeType: 'text/csv');
    if (mounted) toast(context, msg);
  }

  @override
  Widget build(BuildContext context) {
    final isSuper =
        ref.watch(authControllerProvider).user?.isSuperAdmin ?? false;
    final p = _preview;
    final r = _result;
    final rows = p?.rows.where((x) => _filter == 'all' || x.status == _filter).toList() ?? const <ImportPreviewRow>[];

    return SingleChildScrollView(
      child: PageColumn(
        maxWidth: 900,
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            IconButton(
                onPressed: () => context.go('/employees'),
                icon: const Icon(Icons.arrow_back)),
            Text('Employee import',
                style: Theme.of(context).textTheme.headlineSmall),
          ]),
          const Text(
              'Validate an Excel/CSV file, review the preview, then a Super Admin approves the import.',
              style: TextStyle(color: Brand.ink500)),
          const SizedBox(height: 16),
          if (_error != null) InlineError(_error!),
          Card(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text('1. Get the template',
                    style: Theme.of(context).textTheme.titleMedium),
                const SizedBox(height: 8),
                OutlinedButton.icon(
                    onPressed: _template,
                    icon: const Icon(Icons.download),
                    label: const Text('Download template')),
                const SizedBox(height: 20),
                Text('2. Upload and validate',
                    style: Theme.of(context).textTheme.titleMedium),
                const SizedBox(height: 8),
                Wrap(spacing: 12, runSpacing: 8, crossAxisAlignment: WrapCrossAlignment.center, children: [
                  OutlinedButton.icon(
                      onPressed: _busy ? null : _pick,
                      icon: const Icon(Icons.attach_file),
                      label: const Text('Choose .xlsx / .csv')),
                  if (_file != null) Text(_file!.name),
                  FilledButton(
                      onPressed: _busy || _file == null ? null : _runPreview,
                      child: Text(_busy ? 'Working…' : 'Validate file')),
                ]),
              ]),
            ),
          ),
          if (p != null) ...[
            const SizedBox(height: 16),
            Card(
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text('Preview', style: Theme.of(context).textTheme.titleMedium),
                  const SizedBox(height: 8),
                  Wrap(spacing: 16, children: [
                    Text('${p.totalRows} rows'),
                    Text('${p.ready} ready',
                        style: const TextStyle(color: Brand.success)),
                    Text('${p.existing} existing'),
                    Text('${p.errors} errors',
                        style: TextStyle(
                            color: p.errors > 0 ? Brand.danger : null)),
                  ]),
                  if (p.unknownColumns.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.only(top: 8),
                      child: Text(
                          'Unknown columns ignored: ${p.unknownColumns.join(', ')}',
                          style: const TextStyle(color: Brand.warning)),
                    ),
                  const SizedBox(height: 12),
                  Wrap(spacing: 8, children: [
                    for (final f in const ['all', 'error', 'ready', 'exists'])
                      ChoiceChip(
                        label: Text(f),
                        selected: _filter == f,
                        onSelected: (_) => setState(() => _filter = f),
                      ),
                    TextButton.icon(
                        onPressed: _errorReport,
                        icon: const Icon(Icons.download, size: 18),
                        label: const Text('Error report (CSV)')),
                  ]),
                  const Divider(),
                  for (final row in rows)
                    ListTile(
                      dense: true,
                      contentPadding: EdgeInsets.zero,
                      leading: Icon(
                        row.status == 'ready'
                            ? Icons.check_circle_outline
                            : row.status == 'error'
                                ? Icons.error_outline
                                : Icons.info_outline,
                        color: row.status == 'ready'
                            ? Brand.success
                            : row.status == 'error'
                                ? Brand.danger
                                : Brand.ink500,
                      ),
                      title: Text(
                          'Row ${row.row}: ${row.employeeCode} ${row.name}'),
                      subtitle: row.errors.isEmpty
                          ? Text(row.status)
                          : Text(row.errors
                              .map((e) => '${e.field}: ${e.message}')
                              .join('\n')),
                    ),
                  const SizedBox(height: 12),
                  if (!p.canImport)
                    const Text('Fix the errors in the file and validate again.',
                        style: TextStyle(color: Brand.danger))
                  else if (!isSuper)
                    const Text(
                        'The file is valid. Ask a Super Admin to open this page, upload the same file and approve the import.')
                  else ...[
                    CheckboxListTile(
                      contentPadding: EdgeInsets.zero,
                      controlAffinity: ListTileControlAffinity.leading,
                      value: _backup,
                      onChanged: (v) => setState(() => _backup = v ?? false),
                      title: const Text(
                          'I have a recent database backup and want to import this file.'),
                    ),
                    FilledButton(
                        onPressed: _busy || !_backup ? null : _commit,
                        child: Text('Import ${p.ready} employee(s)')),
                  ],
                ]),
              ),
            ),
          ],
          if (r != null) ...[
            const SizedBox(height: 16),
            Card(
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text('Import ${r['status'] ?? 'finished'}',
                      style: Theme.of(context).textTheme.titleMedium),
                  const SizedBox(height: 8),
                  Text('Created: ${r['created'] ?? 0}'),
                  Text('Skipped (already exist): ${r['skippedExisting'] ?? 0}'),
                  for (final f in ((r['failed'] as List?) ?? const []))
                    Text('Row ${f['row']}: ${f['message']}',
                        style: const TextStyle(color: Brand.danger)),
                ]),
              ),
            ),
          ],
        ]),
      ),
    );
  }
}
