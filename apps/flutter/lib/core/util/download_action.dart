import 'package:flutter/widgets.dart';

import '../api/api_client.dart';
import '../api/api_error.dart';
import '../widgets/page_parts.dart';
import 'file_download.dart';

String mimeForFilename(String name) {
  final n = name.toLowerCase();
  if (n.endsWith('.xlsx')) {
    return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
  }
  if (n.endsWith('.csv')) return 'text/csv';
  if (n.endsWith('.txt')) return 'text/plain';
  if (n.endsWith('.pdf')) return 'application/pdf';
  if (n.endsWith('.html')) return 'text/html';
  return 'application/octet-stream';
}

/// Fetches a file, hands it to the platform saver and reports the outcome in
/// a snackbar. Returns the file on success.
Future<DownloadedFile?> runDownload(
  BuildContext context,
  Future<DownloadedFile> Function() fetch, {
  String Function(DownloadedFile file)? note,
}) async {
  try {
    final f = await fetch();
    final where = await saveAndOpenFile(f.bytes, f.filename,
        mimeType: f.contentType?.split(';').first ?? mimeForFilename(f.filename));
    if (context.mounted) {
      final extra = note?.call(f);
      showSnack(context, extra == null || extra.isEmpty ? where : '$where. $extra');
    }
    return f;
  } catch (e) {
    if (context.mounted) showSnack(context, errorMessage(e), error: true);
    return null;
  }
}
