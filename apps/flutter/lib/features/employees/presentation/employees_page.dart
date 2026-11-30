import 'package:material_ui/material_ui.dart';

import '../../../core/widgets/placeholder_page.dart';

class EmployeesPage extends StatelessWidget {
  const EmployeesPage({super.key});

  @override
  Widget build(BuildContext context) => const PlaceholderPage(
        title: 'Employees',
        icon: Icons.people_outline,
      );
}
