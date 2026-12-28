import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/api/session.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/util/format.dart';
import '../../../core/widgets/page_parts.dart';
import '../../auth/data/auth_controller.dart';
import '../data/payroll_models.dart';
import '../data/payroll_repository.dart';

/// Payroll home: generate a run and browse existing runs.
class PayrollPage extends ConsumerStatefulWidget {
  const PayrollPage({super.key});

  @override
  ConsumerState<PayrollPage> createState() => _PayrollPageState();
}

class _PayrollPageState extends ConsumerState<PayrollPage> {
  late int _year = DateTime.now().year;
  late int _month = DateTime.now().month;
  int? _filterYear;
  int? _filterMonth;
  bool _busy = false;

  Future<void> _generate() async {
    setState(() => _busy = true);
    try {
      final run =
          await ref.read(payrollRepoProvider).generate(_year, _month);
      ref.invalidate(payrollRunsProvider);
      if (!mounted) return;
      showSnack(context, 'Generated ${run.periodLabel} (${run.status})');
      context.go('/payroll/${run.id}');
    } catch (e) {
      if (mounted) showSnack(context, errorMessage(e), error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(authControllerProvider).user;
    final isSuper = user?.hasAnyRole(const [Roles.superAdmin]) ?? false;
    final runs = ref.watch(payrollRunsProvider);
    final years = List.generate(6, (i) => DateTime.now().year + 1 - i);

    return PageBody(children: [
      Wrap(spacing: 8, runSpacing: 8, children: [
        OutlinedButton.icon(
          onPressed: () => context.go('/payroll/statutory'),
          icon: const Icon(Icons.gavel_outlined),
          label: const Text('Statutory rules'),
        ),
        if (isSuper)
          OutlinedButton.icon(
            onPressed: () => context.go('/payroll/tax-opening'),
            icon: const Icon(Icons.account_balance_outlined),
            label: const Text('TDS opening balances'),
          ),
      ]),
      const SizedBox(height: 16),
      if (isSuper)
        SectionCard(
          title: 'Generate run',
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(
              'Creates (or regenerates) a draft for review. Nothing is posted '
              'until you approve and lock it.',
              style: Theme.of(context)
                  .textTheme
                  .bodySmall
                  ?.copyWith(color: Brand.ink500),
            ),
            const SizedBox(height: 12),
            Wrap(spacing: 12, runSpacing: 12, crossAxisAlignment: WrapCrossAlignment.center, children: [
              SizedBox(
                width: 130,
                child: DropdownButtonFormField<int>(
                  key: const Key('gen-month'),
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
                  key: const Key('gen-year'),
                  initialValue: _year,
                  decoration: const InputDecoration(labelText: 'Year'),
                  items: [
                    for (final y in years)
                      DropdownMenuItem(value: y, child: Text('$y')),
                  ],
                  onChanged: (v) => setState(() => _year = v ?? _year),
                ),
              ),
              FilledButton.icon(
                onPressed: _busy ? null : _generate,
                icon: const Icon(Icons.play_arrow),
                label: Text(_busy ? 'Working…' : 'Generate / regenerate'),
              ),
            ]),
          ]),
        ),
      SectionCard(
        title: 'Payroll runs',
        trailing: Wrap(spacing: 8, children: [
          SizedBox(
            width: 100,
            child: DropdownButtonFormField<int?>(
              initialValue: _filterYear,
              isDense: true,
              decoration: const InputDecoration(labelText: 'Year'),
              items: [
                const DropdownMenuItem(value: null, child: Text('All')),
                for (final y in years)
                  DropdownMenuItem(value: y, child: Text('$y')),
              ],
              onChanged: (v) => setState(() => _filterYear = v),
            ),
          ),
          SizedBox(
            width: 110,
            child: DropdownButtonFormField<int?>(
              initialValue: _filterMonth,
              isDense: true,
              decoration: const InputDecoration(labelText: 'Month'),
              items: [
                const DropdownMenuItem(value: null, child: Text('All')),
                for (var m = 1; m <= 12; m++)
                  DropdownMenuItem(
                      value: m, child: Text(monthNames[m].substring(0, 3))),
              ],
              onChanged: (v) => setState(() => _filterMonth = v),
            ),
          ),
        ]),
        child: runs.when(
          loading: () => const Padding(
              padding: EdgeInsets.all(24),
              child: Center(child: CircularProgressIndicator())),
          error: (e, _) => ErrorView(
              error: e, onRetry: () => ref.invalidate(payrollRunsProvider)),
          data: (list) => _RunList(
            runs: list
                .where((r) => _filterYear == null || r.year == _filterYear)
                .where((r) => _filterMonth == null || r.month == _filterMonth)
                .toList(),
          ),
        ),
      ),
    ]);
  }
}

class _RunList extends StatelessWidget {
  const _RunList({required this.runs});
  final List<PayrollRun> runs;

  @override
  Widget build(BuildContext context) {
    if (runs.isEmpty) {
      return const Padding(
          padding: EdgeInsets.all(16), child: Text('No payroll runs yet.'));
    }
    return Column(children: [
      for (final r in runs)
        ListTile(
          key: ValueKey(r.id),
          contentPadding: EdgeInsets.zero,
          title: Text(r.periodLabel),
          subtitle: Text([
            if (r.lineCount != null) '${r.lineCount} employees',
            if (r.generatedAt != null) 'generated ${fmtDate(r.generatedAt)}',
          ].join(' · ')),
          trailing: Row(mainAxisSize: MainAxisSize.min, children: [
            StatusChip(r.status),
            const Icon(Icons.chevron_right),
          ]),
          onTap: () => context.go('/payroll/${r.id}'),
        ),
    ]);
  }
}
