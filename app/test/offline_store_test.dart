import 'package:flutter_test/flutter_test.dart';
import 'package:taskman/models.dart';
import 'package:taskman/reminder_plan.dart';

import 'support/fake_server.dart';

int at(int d, [int h = 10, int m = 0]) =>
    DateTime(2026, 11, d, h, m).millisecondsSinceEpoch;

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  // Sunday 15 Nov 2026, 10:00 (the week started on Saturday the 14th and ends Friday night the 20th).
  final now = at(15);

  Future<Device> device() async {
    final d = await Device.open(FakeServer()..offline = true);
    d.state.clock = () => now;
    await d.state.setMyPersonId(1);
    return d;
  }

  test('dashboard buckets: overdue, today, week, general, delegated, review, blocked', () async {
    final d = await device();
    final s = d.state;
    Future<Task> add(String title, {int? due, int p = 1, String status = 'todo', List<int> to = const [], int? by, String kind = 'general'}) async {
      final t = await s.addTask(title: title, kind: kind, dueAt: due, priority: p);
      t
        ..status = status
        ..assigneeIds = [...to]
        ..assignedById = by;
      await s.saveTask(t);
      return t;
    }

    final late = await add('late', due: at(14, 18));
    final earlierToday = await add('earlier today', due: at(15, 8));
    final today = await add('today', due: at(15, 17));
    final startsToday = await add('starts today');
    startsToday.startAt = at(15, 9);
    await s.saveTask(startsToday);
    final week = await add('wednesday', due: at(18));
    await add('next saturday', due: at(21));
    await add('done today', due: at(15, 12), status: 'done');
    await add('cancelled', due: at(14), status: 'cancelled');
    final othersTask = await add('for Sara', due: at(15, 12), to: [2], by: 1);
    final mineAssigned = await add('assigned to me', due: at(15, 13), to: [1], by: 2);
    final review = await add('in review', status: 'review');
    final blocked = await add('blocked', status: 'blocked');

    expect(s.dashboardOverdue().map((t) => t.title), [late.title, earlierToday.title]);
    expect(s.dashboardToday().map((t) => t.title), [mineAssigned.title, today.title, startsToday.title]);
    expect(s.dashboardWeek().map((t) => t.title), [week.title]);
    expect(s.delegatedByMe().map((t) => t.id), [othersTask.id]);
    expect(s.reviewTasks().map((t) => t.id), [review.id]);
    expect(s.blockedTasks().map((t) => t.id), [blocked.id]);
    expect(s.generalTasks().length, 10); // every open general task
    expect(s.generalTasks().any((t) => t.isClosed), isFalse);
    await d.close();
  });

  test('assign_mode all: done from one assignee records the part, the last one closes it', () async {
    final d = await device();
    final s = d.state;
    final t = await s.addTask(title: 'امضای قرارداد', kind: 'general');
    t.visibility = 'team';
    await s.assign(t, [1, 2], mode: 'all');
    expect(t.assigneeIds, [1, 2]);
    expect(t.assignedById, 1);

    await s.setStatus(t, 'done');
    expect(t.status, 'doing');
    expect(t.doneIds, [1]);
    expect(s.dashboardToday(), isNot(contains(t))); // my part is finished

    // Person 2 finishes on their device; then here the status flips once everyone is done.
    await s.setMyPersonId(2);
    await s.setStatus(t, 'done');
    expect(t.status, 'done');
    expect(t.doneIds.toSet(), {1, 2});

    // Reopening clears done marks.
    await s.setMyPersonId(1);
    await s.setStatus(t, 'todo');
    expect(t.doneIds, [2]);
    expect(t.isDone, isFalse);
    await d.close();
  });

  test('private general tasks keep one assignee; first mode closes for everyone', () async {
    final d = await device();
    final s = d.state;
    final t = await s.addTask(title: 'x', kind: 'general');
    await s.assign(t, [2, 1]);
    expect(t.assigneeIds, [2]);
    t.visibility = 'team';
    await s.assign(t, [2, 1]);
    expect(t.assigneeIds, [2, 1]);
    await s.setStatus(t, 'done');
    expect(t.isDone, isTrue);
    await d.close();
  });

  test('important by project and eisenhower', () async {
    final d = await device();
    final s = d.state;
    final p = await s.addProject('برج');
    Future<Task> add(String title, {int? due, int pr = 1, bool star = false}) async {
      final t = await s.addTask(title: title, projectId: p.id, dueAt: due, priority: pr);
      t.starred = star;
      await s.saveTask(t);
      return t;
    }

    final a = await add('urgent low', due: at(16), pr: 0); // urgent, not important → delegate
    final b = await add('urgent high', due: at(16, 9), pr: 2); // do
    final c = await add('later starred', due: at(30), star: true); // plan
    final e = await add('later normal', due: at(30)); // drop
    final f = await add('priority 3 no due', pr: 3); // urgent + important → do
    final g = await add('overdue normal', due: at(14)); // urgent → delegate (overdue)
    final m = s.eisenhower();
    expect(m['do']!.map((t) => t.id).toSet(), {b.id, f.id});
    expect(m['plan']!.map((t) => t.id), [c.id]);
    expect(m['delegate']!.map((t) => t.id), [g.id, a.id]);
    expect(m['drop']!.map((t) => t.id), [e.id]);

    final imp = s.importantByProject(perProject: 4);
    // overdue → priority desc → due asc → starred
    expect(imp[p.id]!.map((t) => t.title), ['overdue normal', 'priority 3 no due', 'urgent high', 'later starred']);
    await d.close();
  });

  test('queryTasks filters like GET /api/tasks/query', () async {
    final d = await device();
    final s = d.state;
    final p = await s.addProject('P');
    final t1 = await s.addTask(title: 'Pump test', projectId: p.id, priority: 2, dueAt: at(16));
    t1
      ..tags = ['site', 'qa']
      ..starred = true
      ..assigneeIds = [2];
    await s.saveTask(t1);
    final t2 = await s.addTask(title: 'Invoice', kind: 'general', dueAt: at(20));
    await s.setStatus(t2, 'done');
    await s.addTask(title: 'Inbox note');

    expect(s.queryTasks(projectId: p.id).map((t) => t.id), [t1.id]);
    expect(s.queryTasks(kind: 'inbox').single.title, 'Inbox note');
    expect(s.queryTasks(assignee: 2).single.id, t1.id);
    expect(s.queryTasks(priorityMin: 2).single.id, t1.id);
    expect(s.queryTasks(dueFrom: at(17), dueTo: at(21)).single.id, t2.id);
    expect(s.queryTasks(tag: 'QA').single.id, t1.id);
    expect(s.queryTasks(status: 'done').single.id, t2.id);
    expect(s.queryTasks(status: 'open').length, 2);
    expect(s.queryTasks(q: 'pump').single.id, t1.id);
    expect(s.queryTasks(starred: true).single.id, t1.id);
    await d.close();
  });

  test('folders, ordered projects, timer, comments, links, templates (offline)', () async {
    final d = await device();
    final s = d.state;
    final a = await s.addProject('A');
    final b = await s.addProject('B');
    final c = await s.addProject('C');
    final f = s.newFolder('مشتری ۱');
    await s.saveFolder(f);
    expect(s.folders().single.name, 'مشتری ۱');
    await s.reorderProjects([c, a], folderId: f.id);
    await s.setPinned(b, true);
    expect(s.orderedProjects().map((p) => p.name), ['B', 'C', 'A']);
    expect(s.project(a.id)!.folderId, f.id);

    final t = await s.addTask(title: 'طراحی', projectId: a.id);
    await s.startTimer(t);
    expect(s.runningTimer()!.taskId, t.id);
    expect(t.status, 'doing');
    final t2 = await s.addTask(title: 'دیگر', projectId: a.id);
    await s.startTimer(t2); // stops the first timer
    expect(s.timeEntries(t.id).single.running, isFalse);
    expect(s.runningTimer()!.taskId, t2.id);
    await s.stopTimer(note: 'تمام');
    expect(s.runningTimer(), isNull);
    expect(s.timeEntries(t2.id).single.note, 'تمام');

    await s.addComment(t.id, 'سلام');
    await s.addComment(t.id, '', kind: 'voice', attachmentId: 'att-1');
    expect(s.comments(t.id).map((c) => c.kind), ['text', 'voice']);
    expect(s.comments(t.id).first.authorId, 1);

    await s.addLink(t2.id, t.id);
    expect(s.links(t2.id).single.dependsOnId, t.id);
    expect(s.isWaiting(t2.id), isTrue);
    expect(() => s.addLink(t.id, t2.id), throwsArgumentError); // cycle
    expect(() => s.addLink(t.id, t.id), throwsArgumentError);
    await s.removeLink(s.links(t2.id).single.id);
    expect(s.links(t2.id), isEmpty);
    await s.addTimeEntry(t.id, 600, note: 'دستی');
    expect(s.timeEntries(t.id).first.seconds, 600);
    s.seedPeople(const [Person(id: 7, name: 'Ali', initials: 'A')], me: 7);
    expect(s.people().single.id, 7);
    expect(s.myPersonId, 7);
    await s.setMyPersonId(1);

    final tpl = TaskTemplate(
      id: 'tpl-1',
      name: 'بازدید',
      body: {
        'title': 'بازدید کارگاه',
        'priority': 2,
        'tags': 'site,visit',
        'checklist': [
          {'id': 'x', 't': 'عکس', 'd': true},
          {'id': 'y', 't': 'گزارش'},
        ],
        'subtasks': [
          {'title': 'هماهنگی', 'offset_days': -1, 'assignee_ids': [2]},
          {'title': 'گزارش', 'offset_days': 1},
        ],
        'assignee_ids': [1],
        'visibility': 'team',
      },
      createdAt: 0,
      updatedAt: 0,
    );
    await s.saveTemplate(tpl);
    final due = at(20, 12);
    final ids = await s.applyTemplate('tpl-1', projectId: b.id, dueAt: due);
    expect(ids.length, 3);
    final main = s.task(ids[0])!;
    expect(main.title, 'بازدید کارگاه');
    expect(main.templateId, 'tpl-1');
    expect(main.tags, ['site', 'visit']);
    expect(main.checklist.map((c) => c.t), ['عکس', 'گزارش']);
    expect(main.checklist.every((c) => !c.d), isTrue);
    expect(main.assigneeIds, [1]);
    expect(main.projectId, b.id);
    expect(main.kind, 'project');
    final subs = s.children(main.id);
    expect(subs.map((x) => x.title), ['هماهنگی', 'گزارش']);
    expect(subs[0].dueAt, due - 86400000);
    expect(subs[0].assigneeIds, [2]);
    // Everything was made offline and is queued for sync.
    expect(await d.dirtyCount(), greaterThan(10));
    await d.close();
  });

  test('people list is cached for offline use', () async {
    final server = FakeServer();
    final d = await Device.open(server);
    await d.sync.sync();
    expect(d.state.myPersonId, 1);
    expect(d.state.people().map((p) => p.name), ['یعقوب', 'Sara Ahmadi']);
    final path = d.db.db.path;
    await d.close();
    server.offline = true;
    final again = await Device.open(server, path: path);
    expect(again.state.myPersonId, 1);
    expect(again.state.people().length, 2);
    expect(again.state.person(2)!.initials, 'SA');
    await again.close();
  });

  test('reminder plan: offsets, manual time, only mine, only future, stable ids', () {
    Task t(String id, {int? due, List<int>? offsets, int? remindAt, List<int> to = const [], String status = 'todo'}) => Task(
      id: id,
      title: id,
      dueAt: due,
      remindOffsets: offsets,
      remindAt: remindAt,
      assigneeIds: [...to],
      status: status,
      createdAt: 0,
      updatedAt: 0,
    );
    final tasks = [
      t('a', due: at(16, 10)), // default 1440 + 60 → 15th 10:00 (now, skipped: not future) and 16th 09:00
      t('b', due: at(15, 12), offsets: [30]),
      t('c', remindAt: at(15, 11), to: [1]),
      t('d', due: at(16), to: [2]), // someone else's
      t('e', due: at(16), status: 'done'),
      t('f', due: at(14)), // past
    ];
    final plan = planReminders(tasks, now: now, isMine: (x) => x.assigneeIds.isEmpty || x.assigneeIds.contains(1));
    expect(plan.map((r) => '${r.taskId}@${DateTime.fromMillisecondsSinceEpoch(r.fireAt).hour}:${DateTime.fromMillisecondsSinceEpoch(r.fireAt).minute}'), [
      'c@11:0',
      'b@11:30',
      'a@9:0',
    ]);
    expect(plan.first.minutesBefore, isNull);
    expect(reminderNotificationId('a', 5), reminderNotificationId('a', 5));
    expect(reminderNotificationId('a', 5), isNot(reminderNotificationId('a', 6)));
    expect(plan.every((r) => r.id >= 1000), isTrue);
  });

  test('task JSON columns round-trip and tolerate decoded values from the server', () {
    final t = Task.fromMap({
      'id': 't',
      'title': 'x',
      'assignee_ids': [3, '4'],
      'done_ids': '[3]',
      'watcher_ids': null,
      'recurrence': {'freq': 'weekly', 'weekdays': [0, 2]},
      'remind_offsets': '[60]',
      'checklist': '[{"id":"a","t":"one","d":1}]',
      'tags': 'a, b,,c',
      'starred': '1',
      'priority': 3,
      'status': 'blocked',
      'blocked_reason': 'منتظر مصالح',
      'project_id': null,
    });
    expect(t.kind, 'inbox');
    expect(t.assigneeIds, [3, 4]);
    expect(t.doneIds, [3]);
    expect(t.recurrence!['weekdays'], [0, 2]);
    expect(t.remindOffsets, [60]);
    expect(t.checklist.single.d, isTrue);
    expect(t.tags, ['a', 'b', 'c']);
    expect(t.starred, isTrue);
    expect(t.isBlocked, isTrue);
    final m = t.toMap();
    expect(m['assignee_ids'], '[3,4]');
    expect(m['tags'], 'a,b,c');
    expect(m['checklist'], '[{"id":"a","t":"one","d":true}]');
    expect(m['recurrence'], '{"freq":"weekly","weekdays":[0,2]}');
    expect(Task.fromMap(m).assigneeIds, [3, 4]);
    final p = Project.fromMap({'id': 'p', 'name': 'n', 'folder_id': 'f', 'sort_order': '4', 'pinned': 1});
    expect([p.folderId, p.sortOrder, p.pinned], ['f', 4, true]);
    expect(Project.fromMap(p.toMap()).pinned, isTrue);
  });
}
