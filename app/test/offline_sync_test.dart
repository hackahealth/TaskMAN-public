import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:taskman/models.dart';
import 'package:taskman/sync.dart';

import 'support/fake_server.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test('create and edit offline, then everything reaches the server on sync', () async {
    final server = FakeServer()..offline = true;
    final d = await Device.open(server);

    final t = await d.state.addTask(title: 'گزارش ماهانه', kind: 'general');
    t
      ..priority = 3
      ..starred = true
      ..tags = ['گزارش', 'مالی']
      ..checklist = [ChecklistItem(id: 'a1', t: 'جمع‌آوری داده')]
      ..remindOffsets = [1440, 60]
      ..dueAt = server.clock + 3600000;
    await d.state.saveTask(t);
    await d.state.addComment(t.id, 'یادداشت آفلاین');
    await d.state.addLink(t.id, (await d.state.addTask(title: 'پیش‌نیاز', kind: 'general')).id);
    await d.state.saveFolder(d.state.newFolder('مشتریان'));

    expect(await d.sync.sync(), isFalse);
    expect(d.sync.status.value.phase, SyncPhase.offline);
    expect(d.sync.status.value.pending, greaterThan(0));
    expect(d.sync.failures, 1);
    expect(d.sync.status.value.nextRetryAt, isNotNull);
    expect(await d.dirtyCount(), greaterThan(0));

    server.offline = false;
    expect(await d.sync.sync(), isTrue);
    expect(d.sync.status.value.phase, SyncPhase.idle);
    expect(d.sync.status.value.pending, 0);
    expect(d.sync.failures, 0);
    expect(await d.dirtyCount(), 0);

    final row = server.rowOf('tasks', t.id);
    expect(row['kind'], 'general');
    expect(row['priority'], 3);
    expect(row['starred'], 1);
    expect(row['tags'], 'گزارش,مالی');
    expect(jsonDecode(row['checklist'] as String), [
      {'id': 'a1', 't': 'جمع‌آوری داده', 'd': false},
    ]);
    expect(row['remind_offsets'], '[1440,60]');
    expect(server.tables['task_comments']!.values.single['body'], 'یادداشت آفلاین');
    expect(server.tables['task_links']!.values.single['task_id'], t.id);
    expect(server.tables['project_folders']!.values.single['name'], 'مشتریان');

    // A second edit after the first sync carries base_rev and is accepted.
    await d.state.toggleChecklist(d.state.task(t.id)!, 'a1');
    expect(await d.sync.sync(), isTrue);
    expect(jsonDecode(server.rowOf('tasks', t.id)['checklist'] as String)[0]['d'], true);
    expect(await d.dirtyCount(), 0);
    await d.close();
  });

  test('backoff grows and is capped', () {
    expect(SyncService.retryDelay(1), const Duration(seconds: 5));
    expect(SyncService.retryDelay(2), const Duration(seconds: 10));
    expect(SyncService.retryDelay(4), const Duration(seconds: 40));
    expect(SyncService.retryDelay(30), const Duration(minutes: 5));
  });

  test('connection drops after the server applied the push: retried without duplicates', () async {
    final server = FakeServer();
    final d = await Device.open(server);
    await d.sync.sync();
    final t = await d.state.addTask(title: 'تماس با پیمانکار', kind: 'general');
    await d.sync.sync();
    final revBefore = server.rowOf('tasks', t.id)['rev'];

    // Edit, then the reply of the push is lost (the server did apply it).
    await d.state.saveTask(d.state.task(t.id)!..title = 'تماس با پیمانکار (فوری)');
    server.dropReplyOnce.add('/api/sync');
    expect(await d.sync.sync(), isFalse);
    expect(server.rowOf('tasks', t.id)['rev'], greaterThan(revBefore));
    expect(await d.dirtyCount(), greaterThan(0)); // still dirty locally: nothing lost

    // Retry: the server rejects the stale base_rev, the app refetches and sees the same content → clean, no conflict.
    expect(await d.sync.sync(), isTrue);
    expect(await d.dirtyCount(), 0);
    expect(await d.db.db.query('sync_conflicts'), isEmpty);
    expect(server.tables['tasks']!.values.where((r) => r['title'].toString().startsWith('تماس')).length, 1);
    expect(d.state.task(t.id)!.title, 'تماس با پیمانکار (فوری)');

    // And later edits keep working (base revision adopted from the server).
    await d.state.saveTask(d.state.task(t.id)!..priority = 2);
    expect(await d.sync.sync(), isTrue);
    expect(server.rowOf('tasks', t.id)['priority'], 2);
    expect(await d.db.db.query('sync_conflicts'), isEmpty);
    await d.close();
  });

  test('app killed mid-sync: unsent rows are still dirty after reopening the database', () async {
    final server = FakeServer()..offline = true;
    final d = await Device.open(server);
    final path = d.db.db.path;
    final t = await d.state.addTask(title: 'ثبت در حالت پرواز');
    await d.close(); // "killed"

    server.offline = false;
    final again = await Device.open(server, path: path);
    expect(again.state.task(t.id)?.title, 'ثبت در حالت پرواز');
    expect(await again.dirtyCount(), greaterThan(0));
    expect(await again.sync.sync(), isTrue);
    expect(server.rowOf('tasks', t.id)['title'], 'ثبت در حالت پرواز');
    expect(server.rowOf('tasks', t.id)['kind'], 'inbox');
    await again.close();
  });

  test('two devices edit the same task: the second is rejected (base_rev), refetched and kept as a conflict', () async {
    final server = FakeServer();
    final a = await Device.open(server);
    final b = await Device.open(server);
    final t = await a.state.addTask(title: 'نقشه طبقه اول', kind: 'general');
    await a.sync.sync();
    await b.sync.sync();
    expect(b.state.task(t.id)?.title, 'نقشه طبقه اول');

    await a.state.saveTask(a.state.task(t.id)!..title = 'نقشه طبقه اول - نسخه A');
    await b.state.saveTask(b.state.task(t.id)!..title = 'نقشه طبقه اول - نسخه B');
    expect(await a.sync.sync(), isTrue);
    expect(await b.sync.sync(), isTrue);

    expect(server.rowOf('tasks', t.id)['title'], 'نقشه طبقه اول - نسخه A');
    final conflicts = await b.db.db.query('sync_conflicts');
    expect(conflicts.single['row_id'], t.id);
    expect(jsonDecode(conflicts.single['server_row'] as String)['title'], 'نقشه طبقه اول - نسخه A');
    expect(b.sync.status.value.conflicts, 1);
    expect(b.sync.status.value.phase, SyncPhase.error);
    // B's draft is kept locally (not overwritten by the pull) until the person merges it.
    expect(b.state.task(t.id)!.title, 'نقشه طبقه اول - نسخه B');
    await a.close();
    await b.close();
  });

  test('server-managed fields are pulled but never pushed', () async {
    final server = FakeServer();
    final d = await Device.open(server);
    final t = await d.state.addTask(title: 'x', kind: 'general');
    await d.sync.sync();
    server.serverEdit('tasks', t.id, {'time_spent_sec': 900, 'delay_risk': 123, 'gcal_event_id': 'ev1'});
    await d.sync.sync();
    final local = d.state.task(t.id)!;
    expect(local.timeSpentSec, 900);
    expect(local.delayRisk, 123);
    local.timeSpentSec = 5; // a local change of a server field is ignored by the server
    await d.state.saveTask(local);
    await d.sync.sync();
    expect(server.rowOf('tasks', t.id)['time_spent_sec'], 900);
    await d.close();
  });

  test('project order goes through the outbox (works offline, sent later)', () async {
    final server = FakeServer();
    final d = await Device.open(server);
    final p1 = await d.state.addProject('A');
    final p2 = await d.state.addProject('B');
    await d.sync.sync();
    server.offline = true;
    await d.state.reorderProjects([p2, p1]);
    expect(d.state.orderedProjects().map((p) => p.name), ['B', 'A']);
    await d.sync.sync();
    server.offline = false;
    await d.sync.sync();
    expect(server.rowOf('projects', p2.id)['sort_order'], 1);
    expect(server.rowOf('projects', p1.id)['sort_order'], 2);
    expect(await d.db.kvGet('outbox'), isNull);
    await d.close();
  });
}
