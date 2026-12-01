import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_error.dart';
import '../data/leave_models.dart';
import '../data/leave_repository.dart';
import 'leave_page.dart';

/// Approvals inbox (L8 + L9): approve or reject with an optional comment.
class ApprovalsTab extends ConsumerWidget {
  const ApprovalsTab({super.key});

  Future<void> _review(BuildContext context, WidgetRef ref,
      LeaveApplication a, bool approve) async {
    final ctrl = TextEditingController();
    final ok = await showDialog<bool>(
      context: context,
      builder: (_) => AlertDialog(
        title: Text(approve ? 'Approve leave' : 'Reject leave'),
        content: TextField(
          key: const ValueKey('review-comment'),
          controller: ctrl,
          decoration: const InputDecoration(labelText: 'Comment (optional)'),
        ),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context, false),
              child: const Text('Back')),
          FilledButton(
              key: const ValueKey('review-confirm'),
              onPressed: () => Navigator.pop(context, true),
              child: Text(approve ? 'Approve' : 'Reject')),
        ],
      ),
    );
    final comment = ctrl.text.trim();
    if (ok != true) return;
    try {
      await ref
          .read(leaveRepoProvider)
          .review(a.id, approve: approve, comment: comment);
      ref.invalidate(leaveApprovalsProvider);
    } catch (e) {
      if (context.mounted) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(errorMessage(e))));
      }
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) => asyncBody(
        ref.watch(leaveApprovalsProvider),
        (apps) => apps.isEmpty
            ? const Center(child: Text('Nothing waiting for approval.'))
            : ListView.separated(
                itemCount: apps.length,
                separatorBuilder: (_, _) => const Divider(height: 1),
                itemBuilder: (_, i) {
                  final a = apps[i];
                  return ListTile(
                    title: Text(
                        '${a.employeeName ?? 'Employee'} (${a.employeeCode ?? ''})'),
                    subtitle: Text(
                        '${a.type?.name ?? 'Leave'}: ${a.fromDate} to ${a.toDate}, ${fmtDays(a.days)} day(s)'
                        '${(a.reason ?? '').isEmpty ? '' : '\n${a.reason}'}'),
                    isThreeLine: (a.reason ?? '').isNotEmpty,
                    trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                      TextButton(
                          key: ValueKey('reject-${a.id}'),
                          onPressed: () => _review(context, ref, a, false),
                          child: const Text('Reject')),
                      FilledButton(
                          key: ValueKey('approve-${a.id}'),
                          onPressed: () => _review(context, ref, a, true),
                          child: const Text('Approve')),
                    ]),
                  );
                }),
        () => ref.invalidate(leaveApprovalsProvider),
      );
}

/// Balance sheet (L11); tap an employee to see their ledger (L16).
class BalanceSheetTab extends ConsumerWidget {
  const BalanceSheetTab({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) => asyncBody(
        ref.watch(balanceSheetProvider),
        (rows) => rows.isEmpty
            ? const Center(child: Text('No employees.'))
            : ListView.separated(
                itemCount: rows.length,
                separatorBuilder: (_, _) => const Divider(height: 1),
                itemBuilder: (_, i) {
                  final r = rows[i];
                  return ListTile(
                    title: Text('${r.name} (${r.code})'),
                    subtitle: Text([
                      for (final b in r.balances)
                        '${b.type?.code ?? '?'} ${fmtDays(b.available)}'
                    ].join('   ')),
                    trailing: const Icon(Icons.chevron_right),
                    onTap: () => showDialog<void>(
                      context: context,
                      builder: (_) => LedgerDialog(employeeId: r.employeeId, name: r.name),
                    ),
                  );
                }),
        () => ref.invalidate(balanceSheetProvider),
      );
}

class LedgerDialog extends ConsumerWidget {
  const LedgerDialog({super.key, required this.employeeId, required this.name});
  final String employeeId;
  final String name;

  @override
  Widget build(BuildContext context, WidgetRef ref) => AlertDialog(
        title: Text('Leave ledger: $name'),
        content: SizedBox(
          width: 480,
          height: 360,
          child: asyncBody(
            ref.watch(ledgerProvider(employeeId)),
            (es) => es.isEmpty
                ? const Center(child: Text('No ledger entries.'))
                : ListView(children: [
                    for (final e in es)
                      ListTile(
                        dense: true,
                        title: Text('${e.entryType}  ${e.days > 0 ? '+' : ''}${fmtDays(e.days)}'),
                        subtitle: Text('${e.createdAt}${(e.note ?? '').isEmpty ? '' : '  ${e.note}'}'),
                        trailing: Text('Bal ${fmtDays(e.balanceAfter)}'),
                      ),
                  ]),
            () => ref.invalidate(ledgerProvider(employeeId)),
          ),
        ),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context),
              child: const Text('Close')),
        ],
      );
}

/// Leave types (L1); HR / Super Admin can seed the defaults (L2).
class LeaveTypesTab extends ConsumerWidget {
  const LeaveTypesTab({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) => asyncBody(
        ref.watch(leaveTypesProvider),
        (types) => ListView(children: [
          Padding(
            padding: const EdgeInsets.all(12),
            child: Align(
              alignment: Alignment.centerLeft,
              child: FilledButton.tonal(
                onPressed: () async {
                  try {
                    await ref.read(leaveRepoProvider).seedTypes();
                    ref.invalidate(leaveTypesProvider);
                  } catch (e) {
                    if (context.mounted) {
                      ScaffoldMessenger.of(context).showSnackBar(
                          SnackBar(content: Text(errorMessage(e))));
                    }
                  }
                },
                child: const Text('Seed default types'),
              ),
            ),
          ),
          for (final t in types)
            ListTile(
              title: Text('${t.name} (${t.code})'),
              subtitle: Text([
                t.isPaid ? 'Paid' : 'Unpaid',
                if (t.requiresAttachment) 'Attachment required',
                if (t.maxDaysPerRequest != null) 'Max ${fmtDays(t.maxDaysPerRequest!)} days',
                if (!t.allowHalfDay) 'No half day',
                if (!t.isActive) 'Inactive',
              ].join(' - ')),
            ),
        ]),
        () => ref.invalidate(leaveTypesProvider),
      );
}
