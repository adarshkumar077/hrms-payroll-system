import 'package:material_ui/material_ui.dart';

import '../theme/app_theme.dart';

/// Stand-in body for feature screens that are not built yet. Replace the
/// `PlaceholderPage(...)` in the feature's page with the real UI.
class PlaceholderPage extends StatelessWidget {
  const PlaceholderPage({
    super.key,
    required this.title,
    required this.icon,
    this.description = 'This screen is coming soon.',
  });

  final String title;
  final IconData icon;
  final String description;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Center(
      child: ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 420),
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Container(
                width: 64,
                height: 64,
                decoration: BoxDecoration(
                  color: Brand.brand50,
                  borderRadius: BorderRadius.circular(18),
                ),
                child: Icon(icon, size: 30, color: Brand.brand600),
              ),
              const SizedBox(height: 16),
              Text(title, style: theme.textTheme.headlineSmall),
              const SizedBox(height: 8),
              Text(
                description,
                textAlign: TextAlign.center,
                style: theme.textTheme.bodyMedium
                    ?.copyWith(color: Brand.ink500),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
