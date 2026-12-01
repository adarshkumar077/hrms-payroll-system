import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../../../core/api/session.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/async_body.dart';
import '../../auth/data/auth_controller.dart';
import '../data/employees_repository.dart';

/// True for Super Admin / HR (can create, edit, change status).
bool canManageEmployees(WidgetRef ref) {
  final u = ref.watch(authControllerProvider).user;
  return u != null && u.hasAnyRole(const [Roles.superAdmin, Roles.hr]);
}

class EmployeesPage extends ConsumerStatefulWidget {
  const EmployeesPage({super.key});

  @override
  ConsumerState<EmployeesPage> createState() => _EmployeesPageState();
}

class _EmployeesPageState extends ConsumerState<EmployeesPage> {
  final _search = TextEditingController();
  final _dept = TextEditingController();

  @override
  void dispose() {
    _search.dispose();
    _dept.dispose();
    super.dispose();
  }

  void _apply({Object? status = _unset, bool? showInactive}) {
    final n = ref.read(employeeQueryProvider.notifier);
    final q = ref.read(employeeQueryProvider);
    n.set(q.copyWith(
      search: _search.text,
      department: _dept.text,
      status: status == _unset ? q.status : status as String?,
      showInactive: showInactive,
      page: 1,
    ));
  }

  static const _unset = Object();

  Future<void> _remove(EmployeeRow row) async {
    final ok = await confirmDialog(
      context,
      'Remove employee',
      'Remove ${row.fullName} (${row.code}) from the active employee list?\n\nTheir login access will be disabled.',
      action: 'Remove',
      danger: true,
    );
    if (!ok || !mounted) return;
    try {
      await ref
          .read(employeesRepoProvider)
          .remove(row.id, reason: 'Removed by HR from active employee list');
      ref.invalidate(employeesListProvider);
    } catch (e) {
      if (mounted) toast(context, errorMessage(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    final q = ref.watch(employeeQueryProvider);
    final list = ref.watch(employeesListProvider);
    final manage = canManageEmployees(ref);
    final wide = isWide(context);

    final filters = Wrap(
      spacing: 12,
      runSpacing: 12,
      crossAxisAlignment: WrapCrossAlignment.center,
      children: [
        SizedBox(
          width: wide ? 300 : double.infinity,
          child: TextField(
            controller: _search,
            decoration: const InputDecoration(
              hintText: 'Search code, name, email, mobile…',
              prefixIcon: Icon(Icons.search),
            ),
            textInputAction: TextInputAction.search,
            onSubmitted: (_) => _apply(),
          ),
        ),
        SizedBox(
          width: wide ? 200 : double.infinity,
          child: TextField(
            controller: _dept,
            decoration: const InputDecoration(hintText: 'Department'),
            onSubmitted: (_) => _apply(),
          ),
        ),
        SizedBox(
          width: wide ? 180 : double.infinity,
          child: DropdownButtonFormField<String?>(
            key: ValueKey('status-${q.status}'),
            initialValue: q.status,
            isExpanded: true,
            decoration: const InputDecoration(hintText: 'Status'),
            items: [
              const DropdownMenuItem(value: null, child: Text('All statuses')),
              for (final s in kEmploymentStatuses)
                DropdownMenuItem(value: s, child: Text(s)),
            ],
            onChanged: (v) => _apply(status: v),
          ),
        ),
        Row(mainAxisSize: MainAxisSize.min, children: [
          Switch(
            value: q.showInactive,
            onChanged: (v) => _apply(showInactive: v),
          ),
          const Text('Show inactive'),
        ]),
        FilledButton(onPressed: _apply, child: const Text('Search')),
      ],
    );

    return PageColumn(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Wrap(
            alignment: WrapAlignment.spaceBetween,
            crossAxisAlignment: WrapCrossAlignment.center,
            runSpacing: 8,
            spacing: 8,
            children: [
              Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text('Employee Directory',
                    style: Theme.of(context).textTheme.headlineSmall),
                Text(
                  list.hasValue
                      ? '${list.requireValue.total} employee${list.requireValue.total == 1 ? '' : 's'}'
                          '${q.showInactive ? ' (including inactive)' : ' (active only)'}'
                      : ' ',
                  style: const TextStyle(color: Brand.ink500),
                ),
              ]),
              if (manage)
                Wrap(spacing: 8, children: [
                  OutlinedButton.icon(
                    onPressed: () => context.go('/employees/import'),
                    icon: const Icon(Icons.upload_file),
                    label: const Text('Import'),
                  ),
                  FilledButton.icon(
                    onPressed: () => context.go('/employees/new'),
                    icon: const Icon(Icons.add),
                    label: const Text('Add employee'),
                  ),
                ]),
            ],
          ),
          const SizedBox(height: 16),
          filters,
          const SizedBox(height: 16),
          Expanded(
            child: AsyncBody<EmployeePage>(
              value: list,
              onRetry: () => ref.invalidate(employeesListProvider),
              data: (page) => Column(children: [
                Expanded(
                  child: page.items.isEmpty
                      ? Center(
                          child: Text(
                            'No employees found.'
                            '${manage ? ' Click Add employee to onboard someone.' : ''}',
                            style: const TextStyle(color: Brand.ink500),
                          ),
                        )
                      : wide
                          ? _Table(page, manage, _remove)
                          : _Cards(page, manage, _remove),
                ),
                _Pager(page: page, onPage: (p) {
                  ref
                      .read(employeeQueryProvider.notifier)
                      .set(q.copyWith(page: p));
                }),
              ]),
            ),
          ),
        ],
      ),
    );
  }
}

class StatusChip extends StatelessWidget {
  const StatusChip(this.status, {super.key, this.active = true});
  final String status;
  final bool active;

  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
        decoration: BoxDecoration(
          color: active ? Brand.brand100 : Brand.ink100,
          borderRadius: BorderRadius.circular(8),
        ),
        child: Text(status,
            style: TextStyle(
                fontSize: 12,
                color: active ? Brand.brand700 : Brand.ink500)),
      );
}

class _Table extends StatelessWidget {
  const _Table(this.page, this.manage, this.onRemove);
  final EmployeePage page;
  final bool manage;
  final void Function(EmployeeRow) onRemove;

  @override
  Widget build(BuildContext context) => Card(
        child: SingleChildScrollView(
          child: SizedBox(
            width: double.infinity,
            child: DataTable(
              showCheckboxColumn: false,
              columns: [
                const DataColumn(label: Text('Code')),
                const DataColumn(label: Text('Name')),
                const DataColumn(label: Text('Department')),
                const DataColumn(label: Text('Designation')),
                const DataColumn(label: Text('Status')),
                const DataColumn(label: Text('Contact')),
                if (manage) const DataColumn(label: Text('')),
              ],
              rows: [
                for (final r in page.items)
                  DataRow(
                    onSelectChanged: (_) => context.go('/employees/${r.id}'),
                    cells: [
                      DataCell(Text(r.code,
                          style: const TextStyle(
                              color: Brand.brand600,
                              fontWeight: FontWeight.w600))),
                      DataCell(Text(r.fullName)),
                      DataCell(Text(r.department ?? '—')),
                      DataCell(Text(r.designation ?? '—')),
                      DataCell(StatusChip(r.status, active: r.isActive)),
                      DataCell(Text(r.email ?? r.mobile ?? '—')),
                      if (manage)
                        DataCell(Row(children: [
                          IconButton(
                            tooltip: 'Edit',
                            icon: const Icon(Icons.edit_outlined, size: 20),
                            onPressed: () =>
                                context.go('/employees/${r.id}/edit'),
                          ),
                          IconButton(
                            tooltip: 'Remove',
                            icon: const Icon(Icons.delete_outline,
                                size: 20, color: Brand.danger),
                            onPressed: () => onRemove(r),
                          ),
                        ])),
                    ],
                  ),
              ],
            ),
          ),
        ),
      );
}

class _Cards extends StatelessWidget {
  const _Cards(this.page, this.manage, this.onRemove);
  final EmployeePage page;
  final bool manage;
  final void Function(EmployeeRow) onRemove;

  @override
  Widget build(BuildContext context) => ListView.separated(
        itemCount: page.items.length,
        separatorBuilder: (_, _) => const SizedBox(height: 8),
        itemBuilder: (context, i) {
          final r = page.items[i];
          return Card(
            child: ListTile(
              onTap: () => context.go('/employees/${r.id}'),
              title: Text('${r.fullName}  ·  ${r.code}'),
              subtitle: Text([
                if (r.designation != null) r.designation!,
                if (r.department != null) r.department!,
                r.email ?? r.mobile ?? '',
              ].where((e) => e.isNotEmpty).join(' · ')),
              trailing: Column(
                mainAxisAlignment: MainAxisAlignment.center,
                children: [StatusChip(r.status, active: r.isActive)],
              ),
              isThreeLine: false,
            ),
          );
        },
      );
}

class _Pager extends StatelessWidget {
  const _Pager({required this.page, required this.onPage});
  final EmployeePage page;
  final void Function(int) onPage;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(top: 8),
        child: Row(mainAxisAlignment: MainAxisAlignment.center, children: [
          IconButton(
            tooltip: 'Previous page',
            onPressed: page.page > 1 ? () => onPage(page.page - 1) : null,
            icon: const Icon(Icons.chevron_left),
          ),
          Text('Page ${page.page} of ${page.pageCount}'),
          IconButton(
            tooltip: 'Next page',
            onPressed:
                page.page < page.pageCount ? () => onPage(page.page + 1) : null,
            icon: const Icon(Icons.chevron_right),
          ),
        ]),
      );
}
