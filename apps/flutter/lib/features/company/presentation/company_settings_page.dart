import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/async_body.dart';
import '../data/company_repository.dart';

class _Loaded {
  _Loaded(this.company, this.settings, this.policies);
  final Json company;
  final List<Json> settings;
  final List<Json> policies;
}

final _companyDataProvider = FutureProvider.autoDispose<_Loaded>(
  (ref) async {
    final repo = ref.watch(companyRepoProvider);
    final r = await Future.wait([
      repo.get(),
      repo.settings(),
      repo.policies(),
    ]);
    return _Loaded(
        r[0] as Json, r[1] as List<Json>, r[2] as List<Json>);
  },
  retry: (_, _) => null,
);

/// Settings > Company: profile, employee visibility, rule settings, policies.
class CompanySettingsPage extends ConsumerWidget {
  const CompanySettingsPage({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final data = ref.watch(_companyDataProvider);
    return AsyncBody<_Loaded>(
      value: data,
      onRetry: () => ref.invalidate(_companyDataProvider),
      data: (d) => DefaultTabController(
        length: 4,
        child: PageColumn(
          maxWidth: 900,
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('Company settings',
                style: Theme.of(context).textTheme.headlineSmall),
            const Text(
                'Super Admin and HR can edit. Visibility switches control what employees can see.',
                style: TextStyle(color: Brand.ink500)),
            const TabBar(isScrollable: true, tabAlignment: TabAlignment.start, tabs: [
              Tab(text: 'Profile'),
              Tab(text: 'Employee visibility'),
              Tab(text: 'Rules & settings'),
              Tab(text: 'Policies'),
            ]),
            Expanded(
              child: TabBarView(children: [
                _scroll(CompanyProfileForm(company: d.company)),
                _scroll(SettingsForm(settings: d.settings, visibilityOnly: true)),
                _scroll(SettingsForm(settings: d.settings)),
                _scroll(PoliciesList(policies: d.policies)),
              ]),
            ),
          ]),
        ),
      ),
    );
  }

  Widget _scroll(Widget w) => SingleChildScrollView(
      padding: const EdgeInsets.only(top: 16, bottom: 32), child: w);
}

class CompanyProfileForm extends ConsumerStatefulWidget {
  const CompanyProfileForm({super.key, required this.company});
  final Json company;

  @override
  ConsumerState<CompanyProfileForm> createState() => _CompanyProfileFormState();
}

class _CompanyProfileFormState extends ConsumerState<CompanyProfileForm> {
  final _form = GlobalKey<FormState>();
  late final Map<String, TextEditingController> _c = {
    for (final (k, _) in kCompanyFields)
      k: TextEditingController(text: (widget.company[k] ?? '') as String),
  };
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    for (final c in _c.values) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _save() async {
    if (!_form.currentState!.validate()) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(companyRepoProvider).update({
        for (final e in _c.entries) e.key: e.value.text.trim(),
      });
      if (mounted) toast(context, 'Company profile saved.');
    } catch (e) {
      if (mounted) setState(() => _error = errorMessage(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Form(
        key: _form,
        child: Card(
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(children: [
              if (_error != null) InlineError(_error!),
              LayoutBuilder(builder: (context, cs) {
                final cols = cs.maxWidth >= 700 ? 2 : 1;
                final w = (cs.maxWidth - (cols - 1) * 12) / cols;
                return Wrap(spacing: 12, runSpacing: 12, children: [
                  for (final (k, l) in kCompanyFields)
                    SizedBox(
                      width: w,
                      child: TextFormField(
                        controller: _c[k],
                        decoration: InputDecoration(labelText: l),
                        validator: k == 'name'
                            ? (v) => (v == null || v.trim().isEmpty)
                                ? 'Company name is required.'
                                : (v.length > 200 ? 'Max 200 characters.' : null)
                            : null,
                      ),
                    ),
                ]);
              }),
              const SizedBox(height: 16),
              Align(
                alignment: Alignment.centerLeft,
                child: FilledButton(
                    onPressed: _busy ? null : _save,
                    child: Text(_busy ? 'Saving…' : 'Save company profile')),
              ),
            ]),
          ),
        ),
      );
}

/// Edits company settings. With [visibilityOnly] shows the employee
/// visibility switches; otherwise the grouped key/value rules.
class SettingsForm extends ConsumerStatefulWidget {
  const SettingsForm(
      {super.key, required this.settings, this.visibilityOnly = false});
  final List<Json> settings;
  final bool visibilityOnly;

  @override
  ConsumerState<SettingsForm> createState() => _SettingsFormState();
}

class _SettingsFormState extends ConsumerState<SettingsForm> {
  late final Map<String, bool> _vis;
  late final Map<String, Object?> _values;
  final _text = <String, TextEditingController>{};
  bool _busy = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    final raw = widget.settings
        .where((s) => s['key'] == kVisibilityKey)
        .map((s) => s['value'])
        .firstOrNull;
    final vis = raw is Map ? raw : const {};
    _vis = {
      for (final (k, _) in kVisibilityFields)
        k: vis[k] == null ? true : vis[k] == true,
    };
    _values = {
      for (final s in widget.settings)
        if (s['key'] != kVisibilityKey) s['key'] as String: s['value'],
    };
  }

  @override
  void dispose() {
    for (final c in _text.values) {
      c.dispose();
    }
    super.dispose();
  }

  TextEditingController _ctl(String key) => _text.putIfAbsent(key, () {
        final v = _values[key];
        return TextEditingController(text: v is String ? v : jsonEncode(v));
      });

  Future<void> _save() async {
    final payload = <String, dynamic>{};
    if (widget.visibilityOnly) {
      payload[kVisibilityKey] = _vis;
    } else {
      for (final e in _values.entries) {
        final v = e.value;
        final c = _text[e.key];
        if (c == null) {
          payload[e.key] = v;
        } else if (v is String) {
          payload[e.key] = c.text;
        } else if (v is num) {
          final n = num.tryParse(c.text.trim());
          if (n == null) {
            setState(() => _error = '"${e.key}" must be a number.');
            return;
          }
          payload[e.key] = n;
        } else {
          try {
            payload[e.key] = jsonDecode(c.text);
          } catch (_) {
            setState(() => _error = '"${e.key}" must be valid JSON.');
            return;
          }
        }
      }
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(companyRepoProvider).saveSettings(payload);
      if (mounted) toast(context, 'Settings saved.');
    } catch (e) {
      if (mounted) setState(() => _error = errorMessage(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final children = <Widget>[];
    if (_error != null) children.add(InlineError(_error!));

    if (widget.visibilityOnly) {
      children.add(const Padding(
        padding: EdgeInsets.only(bottom: 8),
        child: Text('Enabled = visible to employees. Disabled = hidden.',
            style: TextStyle(color: Brand.ink500)),
      ));
      for (final (k, l) in kVisibilityFields) {
        children.add(SwitchListTile(
          dense: true,
          title: Text(l),
          value: _vis[k] ?? true,
          onChanged: (v) => setState(() => _vis[k] = v),
        ));
      }
    } else {
      final groups = <String, List<Json>>{};
      for (final s in widget.settings) {
        if (s['key'] == kVisibilityKey) continue;
        (groups[(s['group'] ?? 'general') as String] ??= []).add(s);
      }
      if (groups.isEmpty) {
        children.add(const Text('No settings configured yet.'));
      }
      for (final g in groups.entries) {
        children.add(Padding(
          padding: const EdgeInsets.only(top: 12, bottom: 4),
          child: Text(g.key.toUpperCase(),
              style: const TextStyle(
                  color: Brand.brand600,
                  fontWeight: FontWeight.w700,
                  fontSize: 12)),
        ));
        for (final s in g.value) {
          final key = s['key'] as String;
          final v = _values[key];
          final label = (s['label'] ?? key) as String;
          children.add(v is bool
              ? SwitchListTile(
                  dense: true,
                  title: Text(label),
                  subtitle: Text(key),
                  value: v,
                  onChanged: (nv) => setState(() => _values[key] = nv),
                )
              : Padding(
                  padding: const EdgeInsets.symmetric(vertical: 6),
                  child: TextField(
                    controller: _ctl(key),
                    keyboardType: v is num ? TextInputType.number : null,
                    decoration: InputDecoration(
                        labelText: label, helperText: key),
                  ),
                ));
        }
      }
    }

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          ...children,
          const SizedBox(height: 16),
          FilledButton(
              onPressed: _busy ? null : _save,
              child: Text(_busy
                  ? 'Saving…'
                  : widget.visibilityOnly
                      ? 'Save visibility'
                      : 'Save all settings')),
        ]),
      ),
    );
  }
}

class PoliciesList extends ConsumerStatefulWidget {
  const PoliciesList({super.key, required this.policies});
  final List<Json> policies;

  @override
  ConsumerState<PoliciesList> createState() => _PoliciesListState();
}

class _PoliciesListState extends ConsumerState<PoliciesList> {
  late final Map<String, bool> _enabled = {
    for (final p in widget.policies) p['code'] as String: p['isEnabled'] == true,
  };

  @override
  Widget build(BuildContext context) => Card(
        child: Column(children: [
          if (widget.policies.isEmpty)
            const ListTile(title: Text('No policies defined.')),
          for (final p in widget.policies)
            SwitchListTile(
              title: Text('${p['title'] ?? p['code']}'),
              subtitle: p['description'] == null
                  ? null
                  : Text('${p['description']}'),
              value: _enabled[p['code']] ?? false,
              onChanged: (v) async {
                final code = p['code'] as String;
                setState(() => _enabled[code] = v);
                try {
                  await ref
                      .read(companyRepoProvider)
                      .setPolicyEnabled(code, v);
                } catch (e) {
                  if (!context.mounted) return;
                  setState(() => _enabled[code] = !v);
                  toast(context, errorMessage(e));
                }
              },
            ),
        ]),
      );
}
