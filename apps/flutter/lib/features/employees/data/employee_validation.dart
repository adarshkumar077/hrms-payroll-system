/// Validation rules mirrored from apps/web/src/lib/form-utils.ts and the API
/// CreateEmployeeDto.
const kGenders = ['Male', 'Female', 'Transgender'];
const kEmploymentTypes = ['Full Time', 'Part Time'];

const kMobileMessage = 'Please enter a valid 10-digit mobile number.';
const kEmployeeCodeExists =
    'Employee Code already exists. Please enter a unique Employee Code.';

String sanitizeMobile(String v) {
  final d = v.replaceAll(RegExp(r'\D'), '');
  return d.length > 10 ? d.substring(0, 10) : d;
}

/// The API requires a 10-digit Indian mobile starting 6 to 9.
bool isValidMobile(String? v) => v != null && RegExp(r'^[6-9][0-9]{9}$').hasMatch(v);

final _emailRe = RegExp(r'^[^\s@]+@[^\s@]+\.[^\s@]+$');

String? validateCode(String? v) =>
    (v == null || v.trim().isEmpty) ? 'Employee Code is required.' : null;
String? validateFirstName(String? v) =>
    (v == null || v.trim().isEmpty) ? 'First name is required.' : null;
String? validateGender(String? v) =>
    (v == null || !kGenders.contains(v)) ? 'Gender is required.' : null;
String? validateMobile(String? v) => isValidMobile(v) ? null : kMobileMessage;
String? validateEmail(String? v) {
  if (v == null || v.trim().isEmpty) return 'Email is required.';
  return _emailRe.hasMatch(v.trim()) ? null : 'Enter a valid email address.';
}

String? validateUsername(String? v) {
  if (v == null || v.trim().isEmpty) return null; // optional
  return v.trim().length < 5 ? 'Username must be at least 5 characters.' : null;
}

String? validatePassword(String? v) {
  if (v == null || v.isEmpty) return 'Password is required.';
  return v.length < 8 ? 'Password must be at least 8 characters.' : null;
}

/// Maps a server error message onto the form field it concerns, as the web
/// does (unique mobile / email / username / employee code).
String? fieldForServerError(String message, {bool hasUsername = false}) {
  final m = message.toLowerCase();
  if (m.contains('employee code')) return 'employeeCode';
  if (m.contains('mobile')) return 'mobile';
  if (m.contains('username') || m.contains('user id')) return 'username';
  if (m.contains('email')) return hasUsername ? 'username' : 'email';
  return null;
}
