import 'dart:io';
import 'dart:typed_data';

import 'package:path/path.dart' as p;
import 'package:path_provider/path_provider.dart';

/// Where a new voice note is recorded (kept until it is uploaded).
Future<String> voicePath(String id, String ext) async {
  final dir = Directory(
    p.join((await getApplicationSupportDirectory()).path, 'voice'),
  );
  await dir.create(recursive: true);
  return p.join(dir.path, '$id.$ext');
}

Future<Uint8List> readVoice(String path) => File(path).readAsBytes();

Future<void> deleteVoice(String? path) async {
  if (path == null) return;
  try {
    await File(path).delete();
  } catch (_) {}
}

/// Temporary copy for the player (downloaded voice notes).
Future<String> tempVoice(Uint8List bytes, String name) async {
  final dir = Directory(
    p.join((await getTemporaryDirectory()).path, 'voice-cache'),
  );
  await dir.create(recursive: true);
  final f = File(p.join(dir.path, p.basename(name)));
  if (!await f.exists() || await f.length() != bytes.length) {
    await f.writeAsBytes(bytes);
  }
  return f.path;
}

/// Keeps a picked file (photo…) in the app's own folder until it is uploaded; returns its path.
Future<String> keepFile(Uint8List bytes, String id, String ext) async {
  final dir = Directory(
    p.join((await getApplicationSupportDirectory()).path, 'attachments'),
  );
  await dir.create(recursive: true);
  final f = File(p.join(dir.path, '$id.$ext'));
  await f.writeAsBytes(bytes, flush: true);
  return f.path;
}

const bool voiceOnWeb = false;
