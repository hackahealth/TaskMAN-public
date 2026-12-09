import 'dart:io';
import 'dart:typed_data';

import 'package:path/path.dart' as p;
import 'package:path_provider/path_provider.dart';

/// Saves bytes to the app's download folder and returns the path.
Future<String> saveBytes(Uint8List bytes, String name) async {
  final dir = await getDownloadsDirectory() ?? await getApplicationDocumentsDirectory();
  await dir.create(recursive: true);
  final f = File(p.join(dir.path, p.basename(name)));
  await f.writeAsBytes(bytes);
  return f.path;
}
