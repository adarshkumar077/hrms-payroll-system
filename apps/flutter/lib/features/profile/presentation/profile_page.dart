import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/util/format.dart';
import '../../../core/widgets/page_parts.dart';
import '../../payroll/data/payroll_models.dart';
import '../data/profile_repository.dart';

/// ESS "My profile": read-only. The API refuses self-edits (403), so changes
/// go through HR.
class ProfilePage extends ConsumerWidget {
  const ProfilePage({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final async = ref.watch(myProfileProvider);
    return async.when(
      loading: () => const Center(child: CircularProgressIndicator()),
      error: (e, _) =>
          ErrorView(error: e, onRetry: () => ref.invalidate(myProfileProvider)),
      data: (p) => ProfileView(profile: p),
    );
  }
}

String _s(Object? v) {
  final s = v?.toString() ?? '';
  return s.isEmpty ? '—' : s;
}

class ProfileView extends StatelessWidget {
  const ProfileView({super.key, required this.profile});
  final Map<String, dynamic> profile;

  @override
  Widget build(BuildContext context) {
    final p = profile;
    final personal = asMap(p['personal']);
    final employment = asMap(p['employment']);
    final bank = asMap(p['bank']);
    final gov = asMap(p['government']);
    final reporting = asMap(p['reportingTo']);
    final contacts = asMapList(p['emergencyContacts']);
    final name = [p['firstName'], p['middleName'], p['lastName']]
        .where((e) => e != null && e.toString().isNotEmpty)
        .join(' ');
    final address = [
      personal['addressLine1'],
      personal['addressLine2'],
      personal['city'],
      personal['state'],
      personal['pincode'],
    ].where((e) => e != null && e.toString().isNotEmpty).join(', ');

    return PageBody(maxWidth: 800, children: [
      const InfoBanner(
        'View only. Employees cannot edit their profile; contact HR or Super '
        'Admin to request changes.',
        color: Colors.blue,
      ),
      SectionCard(
        title: name.isEmpty ? 'My profile' : name,
        child: Column(children: [
          KeyValue('Employee code', _s(p['employeeCode'])),
          KeyValue('Department', _s(p['department'])),
          KeyValue('Designation', _s(p['designation'])),
          KeyValue('Status', _s(p['status'])),
          KeyValue('Joined', fmtDate(parseDate(p['joinedAt']))),
          if (reporting.isNotEmpty)
            KeyValue('Reports to',
                '${_s(reporting['employeeCode'])} ${_s(reporting['firstName'])} ${reporting['lastName'] ?? ''}'.trim()),
        ]),
      ),
      SectionCard(
        title: 'Contact',
        child: Column(children: [
          KeyValue('Work email', _s(p['email'] ?? p['workEmail'])),
          KeyValue('Mobile', _s(p['mobile'])),
          KeyValue('Personal email', _s(p['personalEmail'])),
          KeyValue('Address', address.isEmpty ? '—' : address),
        ]),
      ),
      SectionCard(
        title: 'Employment',
        child: Column(children: [
          KeyValue('Type', _s(employment['employmentType'])),
          KeyValue('Location', _s(employment['workLocation'])),
          KeyValue('Grade / band',
              '${_s(employment['grade'])} / ${_s(employment['band'])}'),
          KeyValue('Shift', _s(employment['shiftCode'])),
        ]),
      ),
      SectionCard(
        title: 'Bank and statutory (masked)',
        child: Column(children: [
          KeyValue('Bank', _s(bank['bankName'])),
          KeyValue('Account number', maskId(bank['accountNumber'])),
          KeyValue('IFSC', _s(bank['ifsc'])),
          KeyValue('PAN', maskId(gov['panNumber'])),
          KeyValue('UAN', maskId(gov['uan'])),
          KeyValue('ESIC number', maskId(gov['esicNumber'])),
        ]),
      ),
      SectionCard(
        title: 'Emergency contacts',
        child: contacts.isEmpty
            ? const Text('—')
            : Column(children: [
                for (final c in contacts)
                  KeyValue(
                      '${_s(c['name'])}${c['relation'] != null ? ' (${c['relation']})' : ''}',
                      _s(c['phone'])),
              ]),
      ),
    ]);
  }
}
