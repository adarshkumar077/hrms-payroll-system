import 'package:share_plus/share_plus.dart';

Future<bool> openLink(Uri url) async {
  await SharePlus.instance.share(ShareParams(uri: url));
  return true;
}
