import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_theme.dart';

/// Red inline error box (matches the web `text-danger bg-danger-light` row).
class ErrorBox extends StatelessWidget {
  const ErrorBox(this.message, {super.key});

  final String message;

  @override
  Widget build(BuildContext context) => Container(
        width: double.infinity,
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
        decoration: BoxDecoration(
          color: Brand.dangerLight.withValues(alpha: 0.6),
          borderRadius: BorderRadius.circular(12),
        ),
        child: Text(message,
            style: const TextStyle(color: Brand.danger, fontSize: 13)),
      );
}

class InfoBox extends StatelessWidget {
  const InfoBox({super.key, required this.child, this.warning = false});

  final Widget child;
  final bool warning;

  @override
  Widget build(BuildContext context) => Container(
        width: double.infinity,
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
        decoration: BoxDecoration(
          color: warning ? const Color(0xFFFFFBEB) : const Color(0xFFECFDF5),
          borderRadius: BorderRadius.circular(12),
        ),
        child: DefaultTextStyle.merge(
          style: TextStyle(
            fontSize: 13,
            color: warning
                ? const Color(0xFF78350F)
                : const Color(0xFF065F46),
          ),
          child: child,
        ),
      );
}

/// Label above the field, like the web forms.
class LabeledField extends StatelessWidget {
  const LabeledField({super.key, required this.label, required this.child});

  final String label;
  final Widget child;

  @override
  Widget build(BuildContext context) => Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(label,
              style: const TextStyle(
                  fontSize: 13,
                  fontWeight: FontWeight.w500,
                  color: Brand.ink700)),
          const SizedBox(height: 6),
          child,
        ],
      );
}

String? requiredMin(String? v, int min, {String label = 'This field'}) {
  final s = v?.trim() ?? '';
  if (s.isEmpty) return '$label is required';
  if (s.length < min) return '$label must be at least $min characters';
  return null;
}
