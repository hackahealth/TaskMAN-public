import 'dart:math';
import 'dart:typed_data';

import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:taskman/mobile/home_widgets.dart';
import 'package:taskman/upload_queue.dart';

import 'support/fake_server.dart';

Uint8List _bytes(int n, [int seed = 1]) {
  final r = Random(seed);
  return Uint8List.fromList(List.generate(n, (_) => r.nextInt(256)));
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUp(() => UploadQueue.chunkSize = 1000);

  test('chunked upload interrupted mid-file resumes from the next missing chunk', () async {
    final server = FakeServer();
    final d = await Device.open(server);
    final t = await d.state.addTask(title: 'بازدید کارگاه', kind: 'general');
    final data = _bytes(4500); // 5 chunks
    final id = await UploadQueue.add(d.db, taskId: t.id, fileName: 'site.jpg', data: data, kind: 'photo', mime: 'image/jpeg');

    server.failChunkIndex = 3;
    server.failChunkTimes = 1;
    await d.sync.sync();
    // Chunks 0..2 arrived, the connection dropped at chunk 3: progress is stored.
    final q = (await UploadQueue.of(d.db)).single;
    expect(q.nextChunk, 3);
    expect(q.uploadId, isNotNull);
    expect(server.files, isEmpty);

    // "App killed": a new device object on the same database file continues where it stopped.
    final path = d.db.db.path;
    await d.close();
    final again = await Device.open(server, path: path);
    final sentBefore = server.requests.where((r) => r.endsWith('/api/upload/chunk')).length;
    await again.sync.sync();
    final sentAfter = server.requests.where((r) => r.endsWith('/api/upload/chunk')).length;
    expect(sentAfter - sentBefore, 2); // only chunks 3 and 4
    expect(server.files[id], data);
    expect(server.rowOf('attachments', id)['task_id'], t.id);
    expect(await UploadQueue.count(again.db), 0);
    // The attachment row comes back from the server with the same id (no duplicate).
    expect((await again.state.attachmentsOf(t.id)).map((a) => a.id), [id]);
    await again.close();
  });

  test('server lost some chunks (409 missing) → only those are sent again', () async {
    final server = FakeServer();
    final d = await Device.open(server);
    final t = await d.state.addTask(title: 'x', kind: 'general');
    final data = _bytes(3500, 2);
    final id = await UploadQueue.add(d.db, taskId: t.id, fileName: 'a.m4a', data: data, kind: 'voice');
    await d.sync.pushNow();
    // Simulate a previous run that stopped after all chunks but before finish, and the server dropped chunk 1.
    await d.db.db.update('upload_queue', {'upload_id': 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'next_chunk': 4});
    server.chunks['aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'] = {
      0: data.sublist(0, 1000),
      2: data.sublist(2000, 3000),
      3: data.sublist(3000),
    };
    await d.sync.sync();
    expect(server.files[id], data);
    expect(server.rowOf('attachments', id)['kind'], 'voice');
    expect(server.finishCalls, 2);
    await d.close();
  });

  test('offline: the file waits in the queue and nothing is lost', () async {
    final server = FakeServer()..offline = true;
    final d = await Device.open(server);
    final t = await d.state.addTask(title: 'x');
    await UploadQueue.add(d.db, taskId: t.id, fileName: 'n.m4a', data: _bytes(10), kind: 'voice');
    await d.sync.sync();
    expect(await UploadQueue.count(d.db), 1);
    expect(d.sync.status.value.pendingUploads, 1);
    server.offline = false;
    await d.sync.sync();
    expect(await UploadQueue.count(d.db), 0);
    expect(d.sync.status.value.pending, 0);
    await d.close();
  });

  test('widget-created voice and photo inbox items sync with their files', () async {
    final server = FakeServer()..offline = true;
    final d = await Device.open(server);
    // What QuickCapturePage does for mode=voice and mode=photo (offline).
    final voice = await d.state.captureInbox(source: 'widget', title: 'ویس ۱۴۰۵/۰۸/۲۵ (۷ ثانیه)');
    final voiceId = await UploadQueue.add(d.db, taskId: voice.id, fileName: 'voice-1.m4a', data: _bytes(2500, 3), kind: 'voice', durationMs: 7000);
    final photo = await d.state.captureInbox(source: 'widget', title: 'عکس');
    final photoId = await UploadQueue.add(d.db, taskId: photo.id, fileName: 'photo-1.jpg', data: _bytes(1800, 4), kind: 'photo', mime: 'image/jpeg');
    final text = await d.state.captureInbox(text: 'خرید کابل برای پروژه\nدو حلقه', source: 'widget');
    expect(text.title, 'خرید کابل برای پروژه');
    expect(text.description, contains('دو حلقه'));
    expect(d.state.inbox().length, 3);
    await d.sync.sync();
    expect(await UploadQueue.count(d.db), 2);

    server.offline = false;
    await d.sync.sync();
    for (final t in [voice, photo, text]) {
      final row = server.rowOf('tasks', t.id);
      expect(row['kind'], 'inbox');
      expect(row['source'], 'widget');
      expect(row['project_id'], isNull);
    }
    expect(server.rowOf('attachments', voiceId)['kind'], 'voice'); // → server voice-to-task AI flow
    expect(server.rowOf('attachments', voiceId)['task_id'], voice.id);
    expect(server.rowOf('attachments', photoId)['mime'], 'image/jpeg');
    expect(await UploadQueue.count(d.db), 0);
    await d.close();
  });

  test('tasks ticked on the home-screen widget are finished on the next start', () async {
    final server = FakeServer();
    final d = await Device.open(server);
    await d.sync.sync(); // learns my person id (1)
    final now = DateTime.now().millisecondsSinceEpoch;
    final a = await d.state.addTask(title: 'امروز', kind: 'general', dueAt: now + 3600000);
    final b = await d.state.addTask(title: 'دیروز', kind: 'general', dueAt: now - 86400000);
    final payload = HomeWidgets.buildPayload(d.state);
    final items = (payload['items'] as List).cast<Map>();
    expect(items.map((e) => e['id']), [b.id, a.id]); // overdue first
    expect(items.first['overdue'], true);

    SharedPreferences.setMockInitialValues({HomeWidgets.doneKey: '[{"id":"${b.id}","at":1}]'});
    final prefs = await SharedPreferences.getInstance();
    expect(await HomeWidgets.applyPendingDone(d.state, prefs: prefs), 1);
    expect(d.state.task(b.id)!.isDone, isTrue);
    expect(prefs.getString(HomeWidgets.doneKey), isNull);
    await d.sync.sync();
    expect(server.rowOf('tasks', b.id)['status'], 'done');
    await d.close();
  });
}
