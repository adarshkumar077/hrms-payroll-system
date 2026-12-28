import 'package:material_ui/material_ui.dart';

import '../../../core/widgets/placeholder_page.dart';

class SettingsPage extends StatelessWidget {
  const SettingsPage({super.key});

  @override
  Widget build(BuildContext context) => const PlaceholderPage(
        title: 'Settings',
        icon: Icons.settings_outlined,
      );
}
