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

/// Business timezone is India (UTC+05:30, no DST). Edits to attendance times
/// are entered and sent in IST regardless of the device timezone.
const _istOffset = Duration(hours: 5, minutes: 30);

/// Wall-clock `(hour, minute)` in IST for an ISO instant, or null.
({int hour, int minute})? istClock(Object? v) {
  if (v == null) return null;
  final d = DateTime.tryParse(v.toString());
  if (d == null) return null;
  final w = d.toUtc().add(_istOffset);
  return (hour: w.hour, minute: w.minute);
}

/// `2026-11-05T10:15:00+05:30` for a date key and an IST wall-clock time.
String istIso(String date, int hour, int minute) =>
    '${date}T${hour.toString().padLeft(2, '0')}:${minute.toString().padLeft(2, '0')}:00+05:30';

String clockLabel(({int hour, int minute})? c) => c == null
    ? 'Not set'
    : '${c.hour.toString().padLeft(2, '0')}:${c.minute.toString().padLeft(2, '0')}';

/// `5 Nov 2026, 14:05` in local time, or an empty string.
String dateTimeLabel(Object? v) {
  if (v == null) return '';
  final d = DateTime.tryParse(v.toString());
  return d == null ? '' : DateFormat('d MMM yyyy, HH:mm').format(d.toLocal());
}
