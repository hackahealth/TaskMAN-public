import 'dart:typed_data';

import 'package:http/http.dart' as http;

/// In the browser the recorder returns a blob: URL; nothing is written to disk.
Future<String> voicePath(String id, String ext) async => '';

Future<Uint8List> readVoice(String path) async =>
    (await http.get(Uri.parse(path))).bodyBytes;

Future<void> deleteVoice(String? path) async {}

Future<String> tempVoice(Uint8List bytes, String name) async => '';

/// In the browser files stay in memory (the upload queue keeps the bytes).
Future<String> keepFile(Uint8List bytes, String id, String ext) async => '';

const bool voiceOnWeb = true;
