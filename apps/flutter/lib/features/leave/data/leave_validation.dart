import 'leave_models.dart';

/// Requested days: 0.5 for a half day, otherwise the inclusive day count.
num leaveDays(DateTime from, DateTime to, {bool halfDay = false}) {
  if (halfDay) return 0.5;
  final a = DateTime.utc(from.year, from.month, from.day);
  final b = DateTime.utc(to.year, to.month, to.day);
  return b.difference(a).inDays + 1;
}

String _n(num v) => v == v.roundToDouble() ? v.toInt().toString() : v.toString();

/// Client-side mirror of the API rules for POST /me/leave/apply (contract L5).
/// Returns the first error message, or null when the request looks valid. The
/// server stays authoritative (PL probation lock is only enforced there).
String? validateLeave({
  required LeaveType? type,
  required DateTime? from,
  required DateTime? to,
  required bool halfDay,
  String? halfDaySession,
  String? otherNote,
  String? attachmentUrl,
  num? available,
}) {
  if (type == null) return 'Select a leave type';
  if (from == null || to == null) return 'Select from and to dates';
  final f = DateTime(from.year, from.month, from.day);
  final t = DateTime(to.year, to.month, to.day);
  if (t.isBefore(f)) return 'To date must be on or after from date';
  if (halfDay) {
    if (!type.allowHalfDay) return 'Half day is not allowed for ${type.name}';
    if (f != t) return 'A half day must be a single date';
    if (halfDaySession != 'FIRST' && halfDaySession != 'SECOND') {
      return 'Choose first or second half';
    }
  }
  final days = leaveDays(f, t, halfDay: halfDay);
  final max = type.maxDaysPerRequest;
  if (max != null && max > 0 && days > max) {
    return 'Max ${_n(max)} days allowed';
  }
  if (type.code == 'OTHER' && (otherNote ?? '').trim().isEmpty) {
    return 'Please describe the leave type (Other)';
  }
  if (type.requiresAttachment && (attachmentUrl ?? '').trim().isEmpty) {
    return 'Attachment required for this leave type';
  }
  if (type.code != 'OTHER' && type.code != 'CO' && available != null && days > available) {
    return 'Insufficient balance (${_n(available)} available, ${_n(days)} requested)';
  }
  return null;
}
