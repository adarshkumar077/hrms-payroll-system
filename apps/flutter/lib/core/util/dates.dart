import 'package:intl/intl.dart';

/// `YYYY-MM-DD` key for a date-only value that may arrive as `2026-11-30` or
/// `2026-11-30T00:00:00.000Z` (contract 1.7).
String dateKeyOf(Object? v) {
  final s = v?.toString() ?? '';
  return s.length >= 10 ? s.substring(0, 10) : s;
}

String dateKey(DateTime d) => DateFormat('yyyy-MM-dd').format(d);

/// Parses a date-only value as a plain calendar date (no timezone shift).
DateTime? parseDateOnly(Object? v) {
  final k = dateKeyOf(v);
  if (k.length != 10) return null;
  return DateTime.tryParse(k);
}

/// Local `HH:mm` for an ISO date-time, or `--:--`.
String timeOf(Object? v) {
  if (v == null) return '--:--';
  final d = DateTime.tryParse(v.toString());
  if (d == null) return '--:--';
  return DateFormat('HH:mm').format(d.toLocal());
}

String minutesLabel(num? m) {
  if (m == null || m <= 0) return '-';
  final mm = m.round();
  return '${mm ~/ 60}h ${(mm % 60).toString().padLeft(2, '0')}m';
}
