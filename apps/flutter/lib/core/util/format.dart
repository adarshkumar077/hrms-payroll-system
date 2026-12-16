import 'package:intl/intl.dart';

final _inr =
    NumberFormat.currency(locale: 'en_IN', symbol: '₹', decimalDigits: 2);
final _num = NumberFormat('#,##,##0.##', 'en_IN');

/// Money as Indian-grouped rupees, e.g. `₹12,34,567.50`.
String inr(num? v) => _inr.format(v ?? 0);

/// Indian-grouped number without symbol.
String inrPlain(num? v) => _num.format(v ?? 0);

const monthNames = [
  '',
  'January',
  'February',
  'March',
  'April',
  'May',
  'June',
  'July',
  'August',
  'September',
  'October',
  'November',
  'December',
];

String monthLabel(int year, int month) =>
    '${month >= 1 && month <= 12 ? monthNames[month] : month} $year';

String periodKey(int year, int month) =>
    '$year-${month.toString().padLeft(2, '0')}';

/// Indian financial year (Apr-Mar) label for a calendar month, e.g. `2026-27`.
String financialYearOf(int year, int month) {
  final start = month >= 4 ? year : year - 1;
  return '$start-${((start + 1) % 100).toString().padLeft(2, '0')}';
}

String fmtDate(DateTime? d) =>
    d == null ? '—' : DateFormat('d MMM yyyy').format(d.toLocal());

DateTime? parseDate(Object? v) => v is String ? DateTime.tryParse(v) : null;

num toNum(Object? v) =>
    v is num ? v : (v is String ? num.tryParse(v) ?? 0 : 0);

/// Parses a nullable money/number field (`null` stays null).
num? numOrNull(Object? v) =>
    v is num ? v : (v is String ? num.tryParse(v) : null);

/// Money, or an em dash when the value is missing. Never renders null as ₹0.
String inrOrDash(num? v) => v == null ? '—' : inr(v);
