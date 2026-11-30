import 'package:material_ui/material_ui.dart';

import '../../../core/widgets/placeholder_page.dart';

class ProfilePage extends StatelessWidget {
  const ProfilePage({super.key});

  @override
  Widget build(BuildContext context) => const PlaceholderPage(
        title: 'My Profile',
        icon: Icons.person_outline,
      );
}
