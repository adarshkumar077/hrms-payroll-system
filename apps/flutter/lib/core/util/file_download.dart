import 'dart:typed_data';

import 'file_download_stub.dart'
    if (dart.library.js_interop) 'file_download_web.dart'
    if (dart.library.io) 'file_download_io.dart' as impl;

/// Cross-platform "save this file for the user".
/// Web: browser download. Mobile/desktop: written to the app documents
/// directory and opened in the share sheet. Returns a short description of
/// where it went (for a snackbar).
Future<String> saveAndOpenFile(
  Uint8List bytes,
  String filename, {
  String? mimeType,
}) =>
    impl.saveAndOpenFile(bytes, filename, mimeType: mimeType);
