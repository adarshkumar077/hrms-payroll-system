import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/util/format.dart';
import '../../../core/widgets/page_parts.dart';
import '../data/payroll_models.dart';
import '../data/payroll_repository.dart';

/// Income-tax slabs, PF, ESI and professional-tax tables used by payroll.
/// The API only exposes GET (contract P8), so this view is read-only.
class StatutoryRulesPage extends ConsumerStatefulWidget {
  const StatutoryRulesPage({super.key});

  @override
  ConsumerState<StatutoryRulesPage> createState() => _StatutoryRulesPageState();
}

class _StatutoryRulesPageState extends ConsumerState<StatutoryRulesPage> {
  String _fy = '';

  @override
  Widget build(BuildContext context) {
    final async = ref.watch(statutoryRulesProvider(_fy));
    return PageBody(maxWidth: 1000, children: [
      Row(children: [
        IconButton(
            tooltip: 'Back to payroll',
            onPressed: () => context.go('/payroll'),
            icon: const Icon(Icons.arrow_back)),
        Expanded(
            child: Text('Statutory rules',
                style: Theme.of(context).textTheme.headlineSmall)),
      ]),
      const SizedBox(height: 8),
      const InfoBanner(
          'Verify with your CA before go-live. These tables are defaults from '
          'the published rules and are used for TDS, PF, ESI and PT. They are '
          'read-only here: the server does not expose an edit endpoint.'),
      async.when(
        loading: () => const Padding(
            padding: EdgeInsets.all(24),
            child: Center(child: CircularProgressIndicator())),
        error: (e, _) => ErrorView(
            error: e, onRetry: () => ref.invalidate(statutoryRulesProvider(_fy))),
        data: (d) => _Body(
          data: d,
          onYear: (y) => setState(() => _fy = y),
        ),
      ),
    ]);
  }
}

String _bandLabel(num lower, num? upTo) =>
    upTo == null ? 'Above ${inr(lower)}' : '${inr(lower)} – ${inr(upTo)}';

class _Body extends StatelessWidget {
  const _Body({required this.data, required this.onYear});
  final StatutoryRules data;
  final ValueChanged<String> onYear;

  @override
  Widget build(BuildContext context) {
    final r = data.rules;
    final tax = asMap(r['incomeTax']);
    final regimes = asMap(tax['regimes']);
    final pf = asMap(r['pf']);
    final esi = asMap(r['esi']);
    final pt = asMap(r['professionalTax']);
    final notes = (r['notes'] as List? ?? const []).map((e) => '$e').toList();
    final t = Theme.of(context).textTheme;

    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      Wrap(spacing: 16, runSpacing: 8, crossAxisAlignment: WrapCrossAlignment.center, children: [
        SizedBox(
          width: 220,
          child: DropdownButtonFormField<String>(
            initialValue: data.availableYears.contains(data.financialYear)
                ? data.financialYear
                : null,
            decoration: const InputDecoration(labelText: 'Financial year'),
            items: [
              for (final y in data.availableYears)
                DropdownMenuItem(
                    value: y,
                    child: Text(
                        'FY $y${y == data.currentFinancialYear ? ' (current)' : ''}')),
            ],
            onChanged: (v) => onYear(v ?? ''),
          ),
        ),
        Text(
          'Source: ${data.source == 'DATABASE' ? 'company rule set' : 'built-in defaults'}'
          '${data.verifyWithCa ? ' · not yet verified' : ' · verified'}',
          style: t.bodySmall?.copyWith(color: Brand.ink500),
        ),
      ]),
      const SizedBox(height: 16),
      LayoutBuilder(builder: (context, c) {
        final cards = [
          _RegimeCard('New regime', asMap(regimes['NEW'])),
          _RegimeCard('Old regime', asMap(regimes['OLD'])),
        ];
        return c.maxWidth >= 700
            ? Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                for (final w in cards) Expanded(child: w),
              ])
            : Column(children: cards);
      }),
      if (tax.isNotEmpty)
        Padding(
          padding: const EdgeInsets.only(bottom: 16),
          child: Text(
            'Health & education cess ${tax['cessPercent']}% · surcharge marginal relief '
            '${tax['surchargeMarginalRelief'] == true ? 'on' : 'off'}',
            style: t.bodySmall?.copyWith(color: Brand.ink500),
          ),
        ),
      SectionCard(title: 'Provident Fund', child: Column(children: [
        KeyValue('Employee', '${pf['employeePercent']}% of Basic + DA'),
        KeyValue('Wage ceiling', inr(toNum(pf['wageCeiling']))),
        KeyValue('Capped at ceiling', pf['restrictToWageCeiling'] == true ? 'Yes' : 'No'),
        KeyValue('Employer', '${pf['employerPercent']}% (EPS ${pf['epsPercent']}% up to ${inr(toNum(pf['epsWageCeiling']))})'),
      ])),
      SectionCard(title: 'ESI', child: Column(children: [
        KeyValue('Applies when monthly gross ≤', inr(toNum(esi['grossThreshold']))),
        KeyValue('Employee', '${esi['employeePercent']}%'),
        KeyValue('Employer', '${esi['employerPercent']}%'),
        KeyValue('Contribution periods', esi['contributionPeriods'] == true ? 'Eligibility fixed per period' : 'Off'),
      ])),
      SectionCard(
        title: 'Professional tax (monthly gross)',
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          for (final e in pt.entries.where((e) => e.key != 'NONE'))
            _PtState(code: e.key, state: asMap(e.value)),
        ]),
      ),
      if (notes.isNotEmpty)
        for (final n in notes)
          Padding(
            padding: const EdgeInsets.only(bottom: 4),
            child: Text('• $n',
                style: t.bodySmall?.copyWith(color: Brand.ink500)),
          ),
    ]);
  }
}

class _RegimeCard extends StatelessWidget {
  const _RegimeCard(this.title, this.r);
  final String title;
  final Map<String, dynamic> r;

  @override
  Widget build(BuildContext context) {
    final slabs = asMapList(r['slabs']);
    num lower = 0;
    final rows = <TableRow>[];
    for (final s in slabs) {
      final upTo = s['upTo'] == null ? null : toNum(s['upTo']);
      rows.add(TableRow(children: [
        Padding(
            padding: const EdgeInsets.symmetric(vertical: 4),
            child: Text(_bandLabel(lower, upTo))),
        Padding(
            padding: const EdgeInsets.symmetric(vertical: 4),
            child: Text('${s['rate']}%', textAlign: TextAlign.right)),
      ]));
      lower = upTo ?? lower;
    }
    final rebate = asMap(r['rebate87A']);
    final surcharge = asMapList(r['surcharge'])
        .map((s) => '${s['rate']}% above ${inr(toNum(s['above']))}')
        .join(' · ');
    return Card(
      margin: const EdgeInsets.only(bottom: 16, right: 8),
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(title, style: Theme.of(context).textTheme.titleMedium),
          const SizedBox(height: 8),
          Table(columnWidths: const {1: IntrinsicColumnWidth()}, children: [
            const TableRow(children: [
              Text('Taxable income', style: TextStyle(color: Brand.ink500)),
              Text('Rate', textAlign: TextAlign.right, style: TextStyle(color: Brand.ink500)),
            ]),
            ...rows,
          ]),
          const Divider(height: 20),
          Text('Standard deduction: ${inr(toNum(r['standardDeduction']))}'),
          if (rebate.isNotEmpty)
            Text('87A rebate: up to ${inr(toNum(rebate['maxRebate']))} when income ≤ ${inr(toNum(rebate['incomeLimit']))}'),
          Text('Surcharge: ${surcharge.isEmpty ? 'none' : surcharge}'),
          Text('80C etc. deductions allowed: ${r['allowsChapterVIADeductions'] == true ? 'yes' : 'no'}'),
        ]),
      ),
    );
  }
}

class _PtState extends StatelessWidget {
  const _PtState({required this.code, required this.state});
  final String code;
  final Map<String, dynamic> state;

  @override
  Widget build(BuildContext context) {
    num lower = 0;
    final lines = <String>[];
    for (final s in asMapList(state['slabs'])) {
      final upTo = s['upTo'] == null ? null : toNum(s['upTo']);
      lines.add('${_bandLabel(lower, upTo)}: ${inr(toNum(s['amount']))}');
      lower = upTo ?? lower;
    }
    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text(
            '${state['name'] ?? code} ($code)${state['periodicity'] == 'HALF_YEARLY' ? ' · half-yearly' : ''}',
            style: Theme.of(context).textTheme.titleSmall),
        for (final l in lines) Text(l),
        if (state['notes'] != null)
          Text('${state['notes']}',
              style: Theme.of(context)
                  .textTheme
                  .bodySmall
                  ?.copyWith(color: Brand.ink500)),
      ]),
    );
  }
}
