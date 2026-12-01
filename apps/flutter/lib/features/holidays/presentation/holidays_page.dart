import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/async_body.dart';
import '../../auth/data/auth_controller.dart';
import '../data/holidays_repository.dart';

class HolidaysPage extends ConsumerWidget {
  const HolidaysPage({super.key});

  Future<void> _edit(BuildContext context, WidgetRef ref, {Holiday? h}) async {
    final saved = await showDialog<bool>(
      context: context,
      builder: (_) => HolidayDialog(holiday: h),
    );
    if (saved == true) ref.invalidate(holidaysProvider);
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final year = ref.watch(holidayYearProvider);
    final value = ref.watch(holidaysProvider);
    final manage = ref.watch(authControllerProvider).user?.isAdminRole ?? false;

    return PageColumn(
      maxWidth: 800,
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Wrap(
          alignment: WrapAlignment.spaceBetween,
          crossAxisAlignment: WrapCrossAlignment.center,
          runSpacing: 8,
          children: [
            Text(manage ? 'Holiday Manager' : 'Holiday Calendar',
                style: Theme.of(context).textTheme.headlineSmall),
            Row(mainAxisSize: MainAxisSize.min, children: [
              IconButton(
                tooltip: 'Previous year',
                icon: const Icon(Icons.chevron_left),
                onPressed: () =>
                    ref.read(holidayYearProvider.notifier).set(year - 1),
              ),
              Text('$year',
                  style: Theme.of(context).textTheme.titleMedium),
              IconButton(
                tooltip: 'Next year',
                icon: const Icon(Icons.chevron_right),
                onPressed: () =>
                    ref.read(holidayYearProvider.notifier).set(year + 1),
              ),
              if (manage)
                FilledButton.icon(
                  onPressed: () => _edit(context, ref),
                  icon: const Icon(Icons.add),
                  label: const Text('Add holiday'),
                ),
            ]),
          ],
        ),
        const SizedBox(height: 4),
        const Text(
          'Sundays and the last Saturday of each month are automatic paid weekly offs.',
          style: TextStyle(color: Brand.ink500),
        ),
        const SizedBox(height: 12),
        Expanded(
          child: AsyncBody<List<Holiday>>(
            value: value,
            onRetry: () => ref.invalidate(holidaysProvider),
            data: (items) {
              if (items.isEmpty) {
                return const Center(
                    child: Text('No holidays for this year.',
                        style: TextStyle(color: Brand.ink500)));
              }
              final groups = <int, List<Holiday>>{};
              for (final h in items) {
                (groups[h.dateTime.month] ??= []).add(h);
              }
              return ListView(children: [
                for (final e in groups.entries) ...[
                  Padding(
                    padding: const EdgeInsets.only(top: 12, bottom: 4),
                    child: Text(
                        DateFormat('MMMM').format(DateTime(2000, e.key)),
                        style: const TextStyle(
                            color: Brand.brand700,
                            fontWeight: FontWeight.w600)),
                  ),
                  Card(
                    child: Column(children: [
                      for (final h in e.value)
                        ListTile(
                          title: Text(h.name),
                          subtitle: Text(
                              '${DateFormat('EEE, dd MMM yyyy').format(h.dateTime)} · ${holidayTypeLabel(h.type)} · ${h.isPaid ? 'Paid' : 'Unpaid'}'
                              '${h.lastSaturdayOverride ? ' · Last Saturday override' : ''}'),
                          trailing: manage
                              ? Row(mainAxisSize: MainAxisSize.min, children: [
                                  IconButton(
                                    tooltip: 'Edit',
                                    icon: const Icon(Icons.edit_outlined),
                                    onPressed: () => _edit(context, ref, h: h),
                                  ),
                                  IconButton(
                                    tooltip: 'Delete',
                                    icon: const Icon(Icons.delete_outline,
                                        color: Brand.danger),
                                    onPressed: () async {
                                      final ok = await confirmDialog(
                                          context,
                                          'Delete holiday',
                                          'Delete "${h.name}"?',
                                          action: 'Delete',
                                          danger: true);
                                      if (!ok) return;
                                      try {
                                        await ref
                                            .read(holidaysRepoProvider)
                                            .delete(h.id);
                                        ref.invalidate(holidaysProvider);
                                      } catch (err) {
                                        if (context.mounted) {
                                          toast(context, errorMessage(err));
                                        }
                                      }
                                    },
                                  ),
                                ])
                              : null,
                        ),
                    ]),
                  ),
                ],
              ]);
            },
          ),
        ),
      ]),
    );
  }
}

/// Add / edit dialog. Validation mirrors the web: name and date required.
class HolidayDialog extends ConsumerStatefulWidget {
  const HolidayDialog({super.key, this.holiday});
  final Holiday? holiday;

  @override
  ConsumerState<HolidayDialog> createState() => _HolidayDialogState();
}

class _HolidayDialogState extends ConsumerState<HolidayDialog> {
  final _form = GlobalKey<FormState>();
  late final _name = TextEditingController(text: widget.holiday?.name);
  late String? _date = widget.holiday?.date;
  late String _type = widget.holiday?.type ?? 'FESTIVAL';
  late bool _paid = widget.holiday?.isPaid ?? true;
  late bool _lastSat = widget.holiday?.lastSaturdayOverride ?? false;
  bool _busy = false;
  String? _error;
  bool _dateTouched = false;

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  Future<void> _pickDate() async {
    final d = await showDatePicker(
      context: context,
      initialDate: _date == null ? DateTime.now() : DateTime.parse(_date!),
      firstDate: DateTime(2000),
      lastDate: DateTime(2100),
    );
    if (d != null) setState(() => _date = DateFormat('yyyy-MM-dd').format(d));
  }

  Future<void> _save() async {
    setState(() => _dateTouched = true);
    if (!_form.currentState!.validate() || _date == null) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    final body = {
      'name': _name.text.trim(),
      'date': _date,
      'type': _type,
      'isPaid': _paid,
      'lastSaturdayOverride': _lastSat,
    };
    try {
      final repo = ref.read(holidaysRepoProvider);
      if (widget.holiday == null) {
        await repo.create({...body, 'scope': 'ALL'});
      } else {
        await repo.update(widget.holiday!.id, body);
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
        title: Text(widget.holiday == null ? 'Add holiday' : 'Edit holiday'),
        content: SizedBox(
          width: 420,
          child: Form(
            key: _form,
            child: SingleChildScrollView(
              child: Column(mainAxisSize: MainAxisSize.min, children: [
                if (_error != null) InlineError(_error!),
                TextFormField(
                  controller: _name,
                  decoration: const InputDecoration(
                      labelText: 'Holiday name (e.g. Diwali)'),
                  validator: (v) => (v == null || v.trim().isEmpty)
                      ? 'Holiday name is required.'
                      : null,
                ),
                const SizedBox(height: 12),
                InkWell(
                  onTap: _pickDate,
                  child: InputDecorator(
                    decoration: InputDecoration(
                      labelText: 'Date',
                      errorText: _dateTouched && _date == null
                          ? 'Date is required.'
                          : null,
                      suffixIcon: const Icon(Icons.calendar_today, size: 18),
                    ),
                    child: Text(_date ?? 'Select date'),
                  ),
                ),
                const SizedBox(height: 12),
                DropdownButtonFormField<String>(
                  initialValue: _type,
                  decoration: const InputDecoration(labelText: 'Type'),
                  items: [
                    for (final (v, l) in kHolidayTypes)
                      DropdownMenuItem(value: v, child: Text(l)),
                  ],
                  onChanged: (v) => setState(() => _type = v!),
                ),
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  title: const Text('Paid'),
                  value: _paid,
                  onChanged: (v) => setState(() => _paid = v),
                ),
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  title: const Text('Override last Saturday weekly off'),
                  value: _lastSat,
                  onChanged: (v) => setState(() => _lastSat = v),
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
