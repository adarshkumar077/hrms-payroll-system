import 'package:web/web.dart' as web;

Future<bool> openLink(Uri url) async {
  web.window.open(url.toString(), '_blank', 'noopener,noreferrer');
  return true;
}
