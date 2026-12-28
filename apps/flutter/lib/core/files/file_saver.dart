import 'file_saver_io.dart' if (dart.library.js_interop) 'file_saver_web.dart'
    as impl;

/// Saves [bytes] as a file the user can reach. Web: triggers a browser
/// download. Mobile/desktop: writes to the app documents directory and opens
/// the system share sheet. Returns a short human description of the result.
Future<String> saveAndShareFile(
  String filename,
  List<int> bytes, {
  String mimeType = 'application/octet-stream',
}) =>
    impl.saveAndShare(filename, bytes, mimeType);
