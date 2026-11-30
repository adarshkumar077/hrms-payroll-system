import 'package:material_ui/material_ui.dart';

import '../../../core/widgets/placeholder_page.dart';

class AttendancePage extends StatelessWidget {
  const AttendancePage({super.key});

  @override
  Widget build(BuildContext context) => const PlaceholderPage(
        title: 'Attendance',
        icon: Icons.fingerprint,
      );
}
