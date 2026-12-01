import 'package:material_ui/material_ui.dart';

/// Brand tokens copied from apps/web/tailwind.config.js and globals.css.
class Brand {
  const Brand._();

  static const brand50 = Color(0xFFEFF6FF);
  static const brand100 = Color(0xFFDBEAFE);
  static const brand200 = Color(0xFFBFDBFE);
  static const brand500 = Color(0xFF3B82F6);
  static const brand600 = Color(0xFF1D4ED8); // Royal Blue
  static const brand700 = Color(0xFF1E40AF);
  static const brand800 = Color(0xFF1E3A8A);
  static const brand900 = Color(0xFF172554);
  static const indigo = Color(0xFF4F46E5);

  static const ink900 = Color(0xFF0F172A);
  static const ink700 = Color(0xFF334155);
  static const ink500 = Color(0xFF64748B);
  static const ink400 = Color(0xFF94A3B8);
  static const ink200 = Color(0xFFE5E7EB); // borders
  static const ink100 = Color(0xFFF1F5F9);

  static const surfaceMuted = Color(0xFFF7F9FC);
  static const success = Color(0xFF10B981);
  static const warning = Color(0xFFF59E0B);
  static const danger = Color(0xFFEF4444);
  static const dangerLight = Color(0xFFFEE2E2);

  static const gradientBanner = LinearGradient(
    begin: Alignment.topLeft,
    end: Alignment.bottomRight,
    colors: [brand800, brand600, indigo],
  );
}

class AppTheme {
  const AppTheme._();

  // The web uses Inter (body) and Plus Jakarta Sans (headings). Fonts are not
  // bundled; the platform falls back to the system UI font.
  static const _sans = 'Inter';
  static const _display = 'PlusJakartaSans';
  static const _fallback = ['Roboto', 'Helvetica', 'Arial', 'sans-serif'];

  static ThemeData light() {
    final scheme = ColorScheme.fromSeed(
      seedColor: Brand.brand600,
      brightness: Brightness.light,
    ).copyWith(
      primary: Brand.brand600,
      onPrimary: Colors.white,
      secondary: Brand.indigo,
      error: Brand.danger,
      surface: Colors.white,
      onSurface: Brand.ink900,
      outline: Brand.ink200,
    );
    final border = OutlineInputBorder(
      borderRadius: BorderRadius.circular(12),
      borderSide: const BorderSide(color: Brand.ink200),
    );
    final base = ThemeData(
      useMaterial3: true,
      colorScheme: scheme,
      fontFamily: _sans,
      fontFamilyFallback: _fallback,
      scaffoldBackgroundColor: Brand.surfaceMuted,
      dividerColor: Brand.ink200,
    );
    TextStyle display(TextStyle? s) => (s ?? const TextStyle()).copyWith(
          fontFamily: _display,
          fontFamilyFallback: _fallback,
          color: Brand.ink900,
          fontWeight: FontWeight.w700,
          letterSpacing: -0.3,
        );
    final t = base.textTheme;
    return base.copyWith(
      textTheme: t.copyWith(
        headlineLarge: display(t.headlineLarge),
        headlineMedium: display(t.headlineMedium),
        headlineSmall: display(t.headlineSmall),
        titleLarge: display(t.titleLarge),
      ),
      appBarTheme: const AppBarTheme(
        backgroundColor: Colors.white,
        foregroundColor: Brand.ink900,
        elevation: 0,
        scrolledUnderElevation: 0,
        surfaceTintColor: Colors.transparent,
      ),
      cardTheme: CardThemeData(
        color: Colors.white,
        elevation: 0,
        margin: EdgeInsets.zero,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(16),
          side: const BorderSide(color: Brand.ink200),
        ),
      ),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: Colors.white,
        border: border,
        enabledBorder: border,
        focusedBorder: border.copyWith(
          borderSide: const BorderSide(color: Brand.brand600, width: 1.6),
        ),
        errorBorder: border.copyWith(
          borderSide: const BorderSide(color: Brand.danger),
        ),
        focusedErrorBorder: border.copyWith(
          borderSide: const BorderSide(color: Brand.danger, width: 1.6),
        ),
        contentPadding:
            const EdgeInsets.symmetric(horizontal: 14, vertical: 14),
      ),
      filledButtonTheme: FilledButtonThemeData(
        style: FilledButton.styleFrom(
          backgroundColor: Brand.brand600,
          foregroundColor: Colors.white,
          minimumSize: const Size.fromHeight(48),
          shape:
              RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
          textStyle: const TextStyle(fontWeight: FontWeight.w600),
        ),
      ),
      navigationBarTheme: const NavigationBarThemeData(
        backgroundColor: Colors.white,
        indicatorColor: Brand.brand50,
      ),
      dividerTheme: const DividerThemeData(color: Brand.ink200, space: 1),
    );
  }
}
