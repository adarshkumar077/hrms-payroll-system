import 'open_link_io.dart' if (dart.library.js_interop) 'open_link_web.dart'
    as impl;

/// Opens an http(s) link. Web: new browser tab. Mobile/desktop: system share
/// sheet (pick Maps / browser). Only http(s) URLs are accepted.
Future<bool> openLink(String url) async {
  final u = Uri.tryParse(url);
  if (u == null || !(u.scheme == 'https' || u.scheme == 'http')) return false;
  return impl.openLink(u);
}
