// Runs only when TASKMAN_TEST_SERVER is set (local integration check of chunked uploads).
import 'dart:io';
import 'dart:math';
import 'dart:typed_data';

import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:taskman/api.dart';
import 'package:taskman/settings.dart';

void main() {
  final server = Platform.environment['TASKMAN_TEST_SERVER'];
  test('chunked upload of a large binary file', () async {
    TestWidgetsFlutterBinding.ensureInitialized();
    HttpOverrides.global = null; // real network for this test
    SharedPreferences.setMockInitialValues({});
    final api = Api(await Settings.load());
    await api.login(server!, 'yaghoob', 'secret123');
    final projects = (await api.tool('list_projects'))['projects'] as List;
    final pid = projects.first['id'] as String;
    final rnd = Random(1);
    final bytes = Uint8List.fromList(List.generate(8 * 1024 * 1024 + 123, (_) => rnd.nextInt(256)));
    var progress = 0.0;
    final r = await api.uploadProjectFile(pid, 'big/', bytes, 'model.dwg', onProgress: (p) => progress = p);
    expect(r['size'], bytes.length);
    expect(progress, 1.0);
    final back = await api.download('/api/files/${r['file_id']}/download');
    expect(back, bytes);
  }, skip: server == null ? 'set TASKMAN_TEST_SERVER' : null);
}
