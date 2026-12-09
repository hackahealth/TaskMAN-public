import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:uuid/uuid.dart';

import 'db.dart';
import 'models.dart';
import 'phone.dart';
import 'l10n.dart';

const _uuid = Uuid();
String newId() => _uuid.v4();

Map<String, String> get statusLabels => {
  'todo': 'انجام نشده'.tr,
  'doing': 'در حال انجام'.tr,
  'blocked': 'مسدود'.tr,
  'review': 'منتظر بازبینی'.tr,
  'done': 'انجام شده'.tr,
  'cancelled': 'لغو شده'.tr,
};
Map<String, String> get sourceLabels => {
  'manual': 'دستی'.tr,
  'call': 'تماس'.tr,
  'sms': 'پیامک'.tr,
  'share': 'پیام‌رسان'.tr,
  'audio': 'فایل صوتی'.tr,
  'widget': 'ویجت'.tr,
  'template': 'قالب'.tr,
};

/// In-memory view of the local database + all mutations (each mutation is logged to history).
class AppState extends ChangeNotifier {
  AppState(this.db);
  final AppDb db;

  /// Called after every local change (used to schedule a background sync).
  VoidCallback? onLocalChange;

  /// Name shown in history for changes made in this app.
  String userName = 'من'.tr;
  Map<String, dynamic>? identity;
  bool moduleAllowed(String module) =>
      identity == null ||
      ((identity!['permissions']?['modules'] ?? []) as List).contains(module);
  bool canEditProject(String id) =>
      identity?['is_admin'] == true ||
      ['editor', 'manager'].contains((identity?['levels'] as Map?)?[id]);
  bool canManageProject(String id) =>
      identity?['is_admin'] == true ||
      (identity?['levels'] as Map?)?[id] == 'manager';
  bool get canCreateProject =>
      identity?['permissions']?['create_project'] == true;
  void setIdentity(Map<String, dynamic> value) {
    identity = value;
    notifyListeners();
  }

  List<Project> _projects = [];
  List<Task> _tasks = [];
  List<Contact> _contacts = [];

  Future<void> load() async {
    _projects = (await db.db.query(
      'projects',
      where: 'deleted = 0',
      orderBy: 'created_at DESC',
    )).map(Project.fromMap).toList();
    _tasks = (await db.db.query(
      'tasks',
      where: 'deleted = 0',
      orderBy: 'sort_order, created_at',
    )).map(Task.fromMap).toList();
    _contacts = (await db.db.query(
      'contacts',
      where: 'deleted = 0',
      orderBy: 'name',
    )).map(Contact.fromMap).toList();
    await _load17();
    notifyListeners();
  }

  void _changed() {
    notifyListeners();
    onLocalChange?.call();
  }

  // ---------------- queries ----------------
  List<Project> get projects =>
      _projects.where((p) => p.status != 'archived').toList();
  List<Project> get archivedProjects =>
      _projects.where((p) => p.status == 'archived').toList();
  Project? project(String? id) =>
      id == null ? null : _projects.where((p) => p.id == id).firstOrNull;
  Task? task(String? id) =>
      id == null ? null : _tasks.where((t) => t.id == id).firstOrNull;

  List<Task> rootTasks(String? projectId) => _tasks
      .where((t) => t.projectId == projectId && t.parentId == null)
      .toList();
  List<Task> children(String parentId) =>
      _tasks.where((t) => t.parentId == parentId).toList();
  List<Task> inbox() => rootTasks(null);
  List<Task> allTasks() => List.unmodifiable(_tasks);

  List<Task> descendants(String taskId) {
    final out = <Task>[];
    for (final c in children(taskId)) {
      out.add(c);
      out.addAll(descendants(c.id));
    }
    return out;
  }

  ({int done, int total}) progress(String? projectId) {
    final ts = _tasks.where((t) => t.projectId == projectId);
    return (done: ts.where((t) => t.isDone).length, total: ts.length);
  }

  List<Contact> contactsOf(String projectId) =>
      _contacts.where((c) => c.projectId == projectId).toList();

  /// The contact (and so the project) a phone number belongs to.
  Contact? contactForPhone(String? phone) {
    if (phoneKey(phone).length < 6) return null;
    return _contacts.where((c) => samePhone(c.phone, phone)).firstOrNull;
  }

  Future<List<HistoryEntry>> historyOfTask(String taskId) async =>
      (await db.db.query(
        'history',
        where: 'task_id = ? AND deleted = 0',
        whereArgs: [taskId],
        orderBy: 'created_at DESC',
      )).map(HistoryEntry.fromMap).toList();

  static const pageSize = 50;

  Future<List<HistoryEntry>> historyOfProject(
    String? projectId, {
    int limit = pageSize,
    int offset = 0,
  }) async => (await db.db.query(
    'history',
    where: projectId == null
        ? 'project_id IS NULL AND deleted = 0'
        : 'project_id = ? AND deleted = 0',
    whereArgs: projectId == null ? null : [projectId],
    orderBy: 'created_at DESC, id DESC',
    limit: limit,
    offset: offset,
  )).map(HistoryEntry.fromMap).toList();

  Future<List<Attachment>> attachmentsOf(String taskId) async =>
      (await db.db.query(
        'attachments',
        where: 'task_id = ? AND deleted = 0',
        whereArgs: [taskId],
        orderBy: 'created_at DESC',
      )).map(Attachment.fromMap).toList();

  // ---------------- history ----------------
  Future<void> log(
    String? projectId,
    String? taskId,
    String action, [
    String? details,
  ]) async {
    if (!moduleAllowed('reports')) return;
    final e = HistoryEntry(
      id: newId(),
      projectId: projectId,
      taskId: taskId,
      action: action,
      details: details,
      actorType: 'user',
      actorName: userName,
      createdAt: nowMs(),
    );
    await db.upsert('history', e.toMap());
  }

  // ---------------- projects ----------------
  Future<Project> addProject(
    String name, {
    String? description,
    String type = 'general',
    int? color,
    String fileView = 'auto',
  }) async {
    final t = nowMs();
    final p = Project(
      id: newId(),
      name: name,
      description: description,
      type: type,
      color: color,
      fileView: fileView,
      createdAt: t,
      updatedAt: t,
    );
    await db.upsert('projects', p.toMap());
    await log(p.id, null, 'project_created', name);
    _projects.insert(0, p);
    _changed();
    return p;
  }

  Future<void> saveProject(
    Project p, {
    String action = 'project_updated',
  }) async {
    p.updatedAt = nowMs();
    await db.upsert('projects', p.toMap());
    await log(p.id, null, action, p.name);
    _changed();
  }

  Future<void> deleteProject(Project p) async {
    final t = nowMs();
    p
      ..deleted = true
      ..updatedAt = t;
    await db.upsert('projects', p.toMap());
    for (final task in _tasks.where((x) => x.projectId == p.id).toList()) {
      task
        ..deleted = true
        ..updatedAt = t;
      await db.upsert('tasks', task.toMap());
    }
    for (final c in contactsOf(p.id)) {
      c
        ..deleted = true
        ..updatedAt = t;
      await db.upsert('contacts', c.toMap());
    }
    await log(p.id, null, 'project_deleted', p.name);
    await load();
    onLocalChange?.call();
  }

  // ---------------- tasks ----------------
  Future<Task> addTask({
    required String title,
    String? projectId,
    String? parentId,
    String? description,
    String source = 'manual',
    String? sourceRef,
    int priority = 1,
    int? dueAt,
    int? createdAt,
    String? kind,
  }) async {
    final t = nowMs();
    final siblings = parentId == null
        ? rootTasks(projectId)
        : children(parentId);
    final task = Task(
      id: newId(),
      projectId: projectId,
      parentId: parentId,
      title: title,
      description: description,
      source: source,
      sourceRef: sourceRef,
      priority: priority,
      dueAt: dueAt,
      sortOrder: siblings.length,
      createdBy: userName,
      createdById: myPersonId,
      kind: projectId != null ? 'project' : (kind ?? 'inbox'),
      descChangedAt: (description ?? '').trim().isEmpty ? null : t,
      createdAt: createdAt ?? t,
      updatedAt: t,
    );
    await db.upsert('tasks', task.toMap());
    await log(
      projectId,
      task.id,
      'task_created',
      '${sourceLabels[source] ?? source}: $title',
    );
    _tasks.add(task);
    _changed();
    return task;
  }

  Future<void> saveTask(
    Task task, {
    String? logDetails,
    bool descriptionChanged = false,
  }) async {
    task.updatedAt = nowMs();
    if (descriptionChanged) task.descChangedAt = task.updatedAt;
    _normalize(task);
    await db.upsert('tasks', task.toMap());
    if (!_tasks.contains(task)) {
      _tasks.removeWhere((x) => x.id == task.id);
      _tasks.add(task);
    }
    await log(
      task.projectId,
      task.id,
      'task_updated',
      logDetails ?? task.title,
    );
    _changed();
  }

  /// Changing status cascades: "done" on a parent completes the whole sub-tree.
  /// Several assignees with assign_mode "all": "done" from an assignee only records their part (done_ids); the task
  /// is done when every assignee finished (same rule as the server).
  Future<void> setStatus(Task task, String status) async {
    final t = nowMs();
    final me = myPersonId;
    if (task.assignMode == 'all' &&
        task.assigneeIds.length > 1 &&
        me != null &&
        task.assigneeIds.contains(me)) {
      if (status == 'done') {
        if (!task.doneIds.contains(me)) task.doneIds = [...task.doneIds, me];
        if (!task.assigneeIds.every(task.doneIds.contains)) {
          if (task.status == 'todo') task.status = 'doing';
          task.updatedAt = t;
          await db.upsert('tasks', task.toMap());
          await log(
            task.projectId,
            task.id,
            'status',
            '${task.title} ← ${'سهم من انجام شد'.tr} (${task.doneIds.length}/${task.assigneeIds.length})',
          );
          _changed();
          return;
        }
      } else if (task.doneIds.contains(me)) {
        task.doneIds = task.doneIds.where((id) => id != me).toList();
        task.updatedAt = t;
      }
    } else if (status == 'done' && task.assignMode == 'all') {
      task.doneIds = [...task.assigneeIds];
    } else if (status != 'done' && task.isDone) {
      task.doneIds = [];
    }
    if (status != 'blocked') task.blockedReason = null;
    if ((status == 'done' || status == 'cancelled') &&
        runningTimer()?.taskId == task.id) {
      await stopTimer();
    }
    final affected = [task, if (status == 'done') ...descendants(task.id)];
    for (final x in affected) {
      if (x.status == status && x.updatedAt != t) continue;
      x
        ..status = status
        ..completedAt = status == 'done' ? t : null
        ..updatedAt = t;
      await db.upsert('tasks', x.toMap());
    }
    await log(
      task.projectId,
      task.id,
      'status',
      '${task.title} ← ${statusLabels[status]}',
    );
    // Re-opening a child re-opens its done ancestors.
    if (status != 'done') {
      var parent = task.parentId == null ? null : this.task(task.parentId);
      while (parent != null && parent.isDone) {
        parent
          ..status = 'todo'
          ..completedAt = null
          ..updatedAt = t;
        await db.upsert('tasks', parent.toMap());
        parent = parent.parentId == null ? null : this.task(parent.parentId);
      }
    }
    _changed();
  }

  Future<void> deleteTask(Task task) async {
    final t = nowMs();
    for (final x in [task, ...descendants(task.id)]) {
      x
        ..deleted = true
        ..updatedAt = t;
      await db.upsert('tasks', x.toMap());
    }
    await log(task.projectId, task.id, 'task_deleted', task.title);
    _tasks.removeWhere((x) => x.deleted);
    _changed();
  }

  /// Moves a task (with its sub-tree) to another project and/or parent.
  Future<void> moveTask(
    Task task, {
    String? projectId,
    String? parentId,
  }) async {
    if (parentId != null &&
        (parentId == task.id ||
            descendants(task.id).any((d) => d.id == parentId))) {
      throw ArgumentError('cannot move a task under itself');
    }
    final t = nowMs();
    final from = project(task.projectId)?.name ?? 'صندوق ورودی'.tr;
    final to = project(projectId)?.name ?? 'صندوق ورودی'.tr;
    task
      ..projectId = projectId
      ..parentId = parentId
      ..kind = projectId != null
          ? 'project'
          : (task.kind == 'project' ? 'inbox' : task.kind)
      ..updatedAt = t;
    await db.upsert('tasks', task.toMap());
    for (final d in descendants(task.id)) {
      d
        ..projectId = projectId
        ..kind = task.kind
        ..updatedAt = t;
      await db.upsert('tasks', d.toMap());
    }
    await log(projectId, task.id, 'task_moved', '${task.title}: $from → $to');
    _changed();
  }

  Future<void> reorder(List<Task> siblings) async {
    final t = nowMs();
    for (var i = 0; i < siblings.length; i++) {
      if (siblings[i].sortOrder == i) continue;
      siblings[i]
        ..sortOrder = i
        ..updatedAt = t;
      await db.upsert('tasks', siblings[i].toMap());
    }
    _tasks.sort(
      (a, b) => a.sortOrder != b.sortOrder
          ? a.sortOrder - b.sortOrder
          : a.createdAt - b.createdAt,
    );
    _changed();
  }

  // ---------------- contacts ----------------
  Future<Contact> addContact(
    String projectId,
    String name,
    String phone, {
    String? role,
  }) async {
    final t = nowMs();
    final c = Contact(
      id: newId(),
      projectId: projectId,
      name: name,
      phone: phone.trim(),
      role: role,
      createdAt: t,
      updatedAt: t,
    );
    await db.upsert('contacts', c.toMap());
    await log(projectId, null, 'contact_added', '$name ($phone)');
    _contacts.add(c);
    _changed();
    return c;
  }

  Future<void> deleteContact(Contact c) async {
    c
      ..deleted = true
      ..updatedAt = nowMs();
    await db.upsert('contacts', c.toMap());
    await log(c.projectId, null, 'contact_removed', '${c.name} (${c.phone})');
    _contacts.remove(c);
    _changed();
  }

  // ---------------- memories ----------------
  Future<List<Memory>> memoriesOf(String? projectId) async =>
      (await db.db.query(
        'memories',
        where: projectId == null
            ? 'project_id IS NULL AND deleted = 0'
            : 'project_id = ? AND deleted = 0',
        whereArgs: projectId == null ? null : [projectId],
        orderBy: 'pinned DESC, updated_at DESC',
      )).map(Memory.fromMap).toList();

  Future<void> addMemory(
    String? projectId,
    String content, {
    String kind = 'note',
    bool pinned = false,
  }) async {
    final t = nowMs();
    final m = Memory(
      id: newId(),
      projectId: projectId,
      kind: kind,
      content: content,
      author: userName,
      pinned: pinned,
      createdAt: t,
      updatedAt: t,
    );
    await db.upsert('memories', m.toMap());
    await log(
      projectId,
      null,
      'memory_added',
      content.length > 200 ? content.substring(0, 200) : content,
    );
    _changed();
  }

  Future<void> saveMemory(Memory m, {bool delete = false}) async {
    m
      ..updatedAt = nowMs()
      ..deleted = delete
      ..author = userName;
    await db.upsert('memories', m.toMap());
    await log(
      m.projectId,
      null,
      delete ? 'memory_removed' : 'memory_updated',
      m.content.length > 200 ? m.content.substring(0, 200) : m.content,
    );
    _changed();
  }

  // ---------------- files (server-managed, read here) ----------------
  Future<List<ProjectFile>> filesOf(
    String projectId, {
    int limit = pageSize,
    int offset = 0,
    bool documentsOnly = false,
  }) async => (await db.db.query(
    'files',
    where:
        'project_id = ? AND deleted = 0'
        "${documentsOnly ? " AND (IFNULL(doc_code, '') <> '' OR IFNULL(category, 'other') <> 'other')" : ''}",
    whereArgs: [projectId],
    orderBy: documentsOnly
        ? "CASE category WHEN 'document' THEN 0 WHEN 'letter' THEN 1 ELSE 2 END, doc_code, path"
        : 'path',
    limit: limit,
    offset: offset,
  )).map(ProjectFile.fromMap).toList();

  /// Tasks whose notes changed since an AI last processed them, plus inbox and stale briefs (local view).
  Future<({int inbox, int notes, int briefs})> pendingCounts() async {
    final notes = _tasks
        .where(
          (t) =>
              !t.isDone &&
              (t.description ?? '').trim().isNotEmpty &&
              (t.descChangedAt ?? 0) > (t.processedAt ?? 0),
        )
        .length;
    var briefs = 0;
    for (final p in projects) {
      final r = await db.db.rawQuery(
        "SELECT COUNT(*) AS c FROM history WHERE project_id = ? AND deleted = 0 AND action <> 'brief_updated' AND created_at > ?",
        [p.id, p.briefUpdatedAt ?? 0],
      );
      if (((r.first['c'] as num?) ?? 0) > 0) briefs++;
    }
    return (
      inbox: inbox().where((t) => !t.isDone).length,
      notes: notes,
      briefs: briefs,
    );
  }

  // =====================================================================
  // 1.7 task manager (offline-first: everything reads SQLite / memory, writes are synced rows)
  // =====================================================================

  List<ProjectFolder> _folders = [];
  List<TaskComment> _comments = [];
  List<TimeEntry> _timeEntries = [];
  List<TaskLink> _links = [];
  List<TaskTemplate> _templates = [];
  List<Person> _people = [];
  final Map<String, List<int>> _projectPeople = {};

  /// The signed-in person (users.id from /api/me `user_id`); kept offline in the local cache.
  int? myPersonId;

  /// Fetches the people list from the server (set by the sync service; null offline/in tests).
  Future<void> Function({String? projectId})? peopleFetcher;

  /// Clock for bucket computations (tests pin it).
  int Function() clock = nowMs;

  Future<void> _load17() async {
    Future<List<Map<String, Object?>>> q(String t, [String? order]) =>
        db.db.query(t, where: 'deleted = 0', orderBy: order);
    _folders = (await q(
      'project_folders',
      'sort_order, name',
    )).map(ProjectFolder.fromMap).toList();
    _comments = (await q(
      'task_comments',
      'created_at',
    )).map(TaskComment.fromMap).toList();
    _timeEntries = (await q(
      'time_entries',
      'started_at DESC',
    )).map(TimeEntry.fromMap).toList();
    _links = (await q(
      'task_links',
      'created_at',
    )).map(TaskLink.fromMap).toList();
    _templates = (await q(
      'task_templates',
      'name',
    )).map(TaskTemplate.fromMap).toList();
    final me = await db.kvGet('me.user_id');
    myPersonId = me == null ? myPersonId : int.tryParse(me);
    _people = _decodePeople(await db.kvGet('people'));
    _projectPeople.clear();
    for (final r in await db.db.query('kv', where: "k LIKE 'people:%'")) {
      final ids = intList(r['v']);
      if (ids != null) {
        _projectPeople[(r['k'] as String).substring(7)] = ids;
      }
    }
  }

  static List<Person> _decodePeople(String? raw) {
    if (raw == null) return [];
    try {
      return (jsonDecode(raw) as List)
          .whereType<Map>()
          .map(Person.fromJson)
          .where((p) => p.id > 0)
          .toList();
    } catch (_) {
      return [];
    }
  }

  /// Stores the identity's person id (from /api/me) for offline use.
  Future<void> setMyPersonId(int? id) async {
    if (id == null || id <= 0 || id == myPersonId) return;
    myPersonId = id;
    await db.kvSet('me.user_id', '$id');
    notifyListeners();
  }

  /// Caches the people list from GET /api/people (all, or for one project).
  Future<void> cachePeople(
    List<Map<String, dynamic>> rows, {
    String? projectId,
  }) async {
    final list = rows.map(Person.fromJson).where((p) => p.id > 0).toList();
    if (projectId == null) {
      _people = list;
      await db.kvSet('people', jsonEncode([for (final p in list) p.toJson()]));
    } else {
      final ids = [for (final p in list) p.id];
      _projectPeople[projectId] = ids;
      await db.kvSet('people:$projectId', jsonEncode(ids));
      // Keep names of people we only know from a project list.
      final known = {for (final p in _people) p.id};
      final extra = list.where((p) => !known.contains(p.id)).toList();
      if (extra.isNotEmpty) {
        _people = [..._people, ...extra];
        await db.kvSet(
          'people',
          jsonEncode([for (final p in _people) p.toJson()]),
        );
      }
    }
    notifyListeners();
  }

  /// Workspace people a task can be assigned to; cached, works offline. With [projectId], only those who can see
  /// that project (fetched in the background the first time; until then everyone is returned).
  List<Person> people({String? projectId}) {
    if (projectId == null) return List.unmodifiable(_people);
    final ids = _projectPeople[projectId];
    if (ids == null) {
      peopleFetcher?.call(projectId: projectId).catchError((_) {});
      return List.unmodifiable(_people);
    }
    return _people.where((p) => ids.contains(p.id)).toList();
  }

  /// Test hook: seeds the in-memory people cache (and optionally my person id) without the network.
  @visibleForTesting
  void seedPeople(
    List<Person> people, {
    int? me,
    Map<String, List<int>>? byProject,
  }) {
    _people = List.of(people);
    if (me != null) myPersonId = me;
    if (byProject != null) _projectPeople.addAll(byProject);
    notifyListeners();
  }

  Person? person(int? id) =>
      id == null ? null : _people.where((p) => p.id == id).firstOrNull;

  // ---------------- buckets ----------------
  static const _day = Duration.millisecondsPerDay;

  int _startOfDay(int ms) {
    final d = DateTime.fromMillisecondsSinceEpoch(ms);
    return DateTime(d.year, d.month, d.day).millisecondsSinceEpoch;
  }

  int _endOfDay(int ms) {
    final d = DateTime.fromMillisecondsSinceEpoch(ms);
    return DateTime(d.year, d.month, d.day + 1).millisecondsSinceEpoch;
  }

  /// End of the current week (weeks start on Saturday).
  int _endOfWeek(int ms) {
    final d = DateTime.fromMillisecondsSinceEpoch(ms);
    // DateTime.weekday: Monday = 1 … Sunday = 7; Saturday = 6.
    final sinceSaturday = (d.weekday - DateTime.saturday) % 7;
    return DateTime(
      d.year,
      d.month,
      d.day - sinceSaturday + 7,
    ).millisecondsSinceEpoch;
  }

  /// Open work for me: not done/cancelled, and my part not finished yet (assign_mode all).
  bool _openForMe(Task t) {
    if (t.deleted || t.isClosed) return false;
    final me = myPersonId;
    if (me != null && t.assignMode == 'all' && t.doneIds.contains(me)) {
      return false;
    }
    return true;
  }

  /// Mine: assigned to me, or nobody is assigned and I created it (or the creator is unknown).
  bool isMine(Task t) {
    final me = myPersonId;
    if (me == null) return true;
    if (t.assigneeIds.isNotEmpty) return t.assigneeIds.contains(me);
    if (t.assigneeType != null && t.assigneeType != 'user') return false;
    return t.createdById == null || t.createdById == me;
  }

  Iterable<Task> get _openMine =>
      _tasks.where((t) => _openForMe(t) && isMine(t));

  static int _byDue(Task a, Task b) {
    final da = a.dueAt ?? (1 << 62), dbb = b.dueAt ?? (1 << 62);
    if (da != dbb) return da.compareTo(dbb);
    if (a.priority != b.priority) return b.priority - a.priority;
    return a.createdAt.compareTo(b.createdAt);
  }

  /// A date-only due (00:00 local) becomes overdue when that day ends; a timed due at that moment.
  bool isOverdue(Task t, [int? now]) {
    if (t.isClosed || t.dueAt == null) return false;
    final n = now ?? clock();
    final d = DateTime.fromMillisecondsSinceEpoch(t.dueAt!);
    final dateOnly = d.hour == 0 && d.minute == 0 && d.second == 0;
    return t.dueAt! < (dateOnly ? _startOfDay(n) : n);
  }

  /// Mine, due today (and not overdue yet) or starting today.
  List<Task> dashboardToday() {
    final now = clock(), start = _startOfDay(now), end = _endOfDay(now);
    return _openMine.where((t) {
      if (isOverdue(t, now)) return false;
      final due = t.dueAt;
      if (due != null) return due < end;
      final s = t.startAt;
      return s != null && s >= start && s < end;
    }).toList()..sort(_byDue);
  }

  /// Mine, past the due time.
  List<Task> dashboardOverdue() {
    final now = clock();
    return _openMine.where((t) => isOverdue(t, now)).toList()..sort(_byDue);
  }

  /// Mine, due later this week (after today, until Friday night).
  List<Task> dashboardWeek() {
    final now = clock(), end = _endOfDay(now), week = _endOfWeek(now);
    return _openMine
        .where((t) => t.dueAt != null && t.dueAt! >= end && t.dueAt! < week)
        .toList()
      ..sort(_byDue);
  }

  /// Open general tasks (no project) I can see.
  List<Task> generalTasks() =>
      _tasks.where((t) => !t.isClosed && t.kind == 'general').toList()
        ..sort(_byDue);

  /// Open tasks I gave to someone else.
  List<Task> delegatedByMe() {
    final me = myPersonId;
    if (me == null) return [];
    return _tasks
        .where(
          (t) =>
              !t.isClosed &&
              t.assigneeIds.isNotEmpty &&
              t.assigneeIds.any((id) => id != me) &&
              (t.assignedById == me ||
                  (t.assignedById == null && t.createdById == me)),
        )
        .toList()
      ..sort(_byDue);
  }

  List<Task> reviewTasks() =>
      _tasks.where((t) => t.status == 'review').toList()..sort(_byDue);

  List<Task> blockedTasks() =>
      _tasks.where((t) => t.status == 'blocked').toList()..sort(_byDue);

  /// Server order for "important": overdue → priority desc → due asc → starred.
  int compareImportant(Task a, Task b, [int? now]) {
    final n = now ?? clock();
    final oa = isOverdue(a, n), ob = isOverdue(b, n);
    if (oa != ob) return oa ? -1 : 1;
    if (a.priority != b.priority) return b.priority - a.priority;
    final da = a.dueAt ?? (1 << 62), dbb = b.dueAt ?? (1 << 62);
    if (da != dbb) return da.compareTo(dbb);
    if (a.starred != b.starred) return a.starred ? -1 : 1;
    return a.createdAt.compareTo(b.createdAt);
  }

  /// Top open tasks of every project (key = project id), projects in their manual order.
  Map<String, List<Task>> importantByProject({int perProject = 5}) {
    final now = clock();
    final out = <String, List<Task>>{};
    for (final p in orderedProjects()) {
      final ts =
          _tasks.where((t) => t.projectId == p.id && !t.isClosed).toList()
            ..sort((a, b) => compareImportant(a, b, now));
      if (ts.isNotEmpty) out[p.id] = ts.take(perProject).toList();
    }
    return out;
  }

  /// Eisenhower matrix of my open tasks. urgent = due within 2 days or priority 3; important = priority ≥ 2 or starred.
  Map<String, List<Task>> eisenhower() {
    final now = clock();
    final out = <String, List<Task>>{
      'do': [],
      'plan': [],
      'delegate': [],
      'drop': [],
    };
    for (final t in _openMine) {
      final urgent =
          t.priority >= 3 || (t.dueAt != null && t.dueAt! <= now + 2 * _day);
      final important = t.priority >= 2 || t.starred;
      out[urgent
              ? (important ? 'do' : 'delegate')
              : (important ? 'plan' : 'drop')]!
          .add(t);
    }
    for (final l in out.values) {
      l.sort((a, b) => compareImportant(a, b, now));
    }
    return out;
  }

  /// Local equivalent of GET /api/tasks/query. [status] may be a comma list, or "open" (not done/cancelled).
  List<Task> queryTasks({
    String? projectId,
    String? kind,
    int? assignee,
    int? priorityMin,
    int? dueFrom,
    int? dueTo,
    String? tag,
    String? status,
    String? q,
    bool? starred,
  }) {
    final statuses = status == null || status.isEmpty
        ? null
        : status.split(',').map((s) => s.trim()).toSet();
    final needle = q?.trim().toLowerCase();
    final tagNeedle = tag?.trim().toLowerCase();
    return _tasks.where((t) {
      if (projectId != null && t.projectId != projectId) return false;
      if (kind != null && t.kind != kind) return false;
      if (assignee != null && !t.assigneeIds.contains(assignee)) return false;
      if (priorityMin != null && t.priority < priorityMin) return false;
      if (dueFrom != null && (t.dueAt == null || t.dueAt! < dueFrom)) {
        return false;
      }
      if (dueTo != null && (t.dueAt == null || t.dueAt! > dueTo)) return false;
      if (tagNeedle != null &&
          tagNeedle.isNotEmpty &&
          !t.tags.any((x) => x.toLowerCase() == tagNeedle)) {
        return false;
      }
      if (statuses != null &&
          !(statuses.contains(t.status) ||
              (statuses.contains('open') && !t.isClosed))) {
        return false;
      }
      if (starred != null && t.starred != starred) return false;
      if (needle != null && needle.isNotEmpty) {
        final hay = '${t.title}\n${t.description ?? ''}\n${t.tags.join(' ')}'
            .toLowerCase();
        if (!hay.contains(needle)) return false;
      }
      return true;
    }).toList()..sort(_byDue);
  }

  // ---------------- assignment / status ----------------
  /// Assign people (users.id). Private general tasks keep at most one assignee (server rule).
  Future<void> assign(Task t, List<int> ids, {String? mode}) async {
    final unique = <int>[];
    for (final id in ids) {
      if (!unique.contains(id)) unique.add(id);
    }
    t
      ..assigneeIds = unique
      ..assignMode = mode ?? t.assignMode
      ..assignedById = myPersonId ?? t.assignedById
      ..doneIds = t.doneIds.where(unique.contains).toList();
    _normalize(t);
    await saveTask(
      t,
      logDetails:
          '${t.title} → ${unique.map((id) => person(id)?.name ?? '#$id').join('، ')}',
    );
  }

  void _normalize(Task t) {
    if (t.projectId != null) {
      t.kind = 'project';
    } else if (t.kind == 'project') {
      t.kind = 'general';
    }
    if (t.kind != 'project' &&
        t.visibility == 'private' &&
        t.assigneeIds.length > 1) {
      t.assigneeIds = [t.assigneeIds.first];
    }
    if (!['first', 'all'].contains(t.assignMode)) t.assignMode = 'first';
    t.priority = t.priority.clamp(0, 3);
    if (t.status != 'blocked') t.blockedReason = null;
  }

  Future<void> toggleChecklist(Task t, String itemId) async {
    final item = t.checklist.where((c) => c.id == itemId).firstOrNull;
    if (item == null) return;
    item.d = !item.d;
    await saveTask(t, logDetails: '${item.d ? '☑' : '☐'} ${item.t}');
  }

  /// New checklist item id (short, unique within the task).
  static String newChecklistId() => newId().substring(0, 8);

  // ---------------- project folders & order ----------------
  List<ProjectFolder> folders() => List.unmodifiable(_folders);

  /// Active projects: pinned first, then the manual order (newest first when equal).
  List<Project> orderedProjects() => projects
    ..sort((a, b) {
      if (a.pinned != b.pinned) return a.pinned ? -1 : 1;
      if (a.sortOrder != b.sortOrder) return a.sortOrder - b.sortOrder;
      return b.createdAt.compareTo(a.createdAt);
    });

  /// [ordered] is the new order of the projects inside [folderId] (null = top level).
  /// Applied locally at once and sent with POST /api/projects/order (members may reorder without managing projects).
  Future<void> reorderProjects(
    List<Project> ordered, {
    String? folderId,
  }) async {
    final t = nowMs();
    for (var i = 0; i < ordered.length; i++) {
      final p = ordered[i];
      p
        ..sortOrder = i + 1
        ..folderId = folderId
        ..updatedAt = t;
      await db.db.update(
        'projects',
        {'sort_order': p.sortOrder, 'folder_id': folderId},
        where: 'id = ?',
        whereArgs: [p.id],
      );
    }
    await enqueueRequest('/api/projects/order', {
      'projects': [
        for (final p in ordered)
          {
            'id': p.id,
            'folder_id': p.folderId,
            'sort_order': p.sortOrder,
            'pinned': p.pinned ? 1 : 0,
          },
      ],
    });
    _changed();
  }

  Future<void> setPinned(Project p, bool pinned) async {
    p.pinned = pinned;
    await db.db.update(
      'projects',
      {'pinned': pinned ? 1 : 0},
      where: 'id = ?',
      whereArgs: [p.id],
    );
    await enqueueRequest('/api/projects/order', {
      'projects': [
        {
          'id': p.id,
          'folder_id': p.folderId,
          'sort_order': p.sortOrder,
          'pinned': pinned ? 1 : 0,
        },
      ],
    });
    _changed();
  }

  Future<void> saveFolder(ProjectFolder f) async {
    f.updatedAt = nowMs();
    if (f.createdAt == 0) f.createdAt = f.updatedAt;
    await db.upsert('project_folders', f.toMap());
    _folders.removeWhere((x) => x.id == f.id);
    if (!f.deleted) _folders.add(f);
    _folders.sort((a, b) => a.sortOrder - b.sortOrder);
    if (f.deleted) {
      // Projects of a removed folder go back to the top level.
      for (final p in _projects.where((p) => p.folderId == f.id).toList()) {
        p.folderId = null;
        await db.db.update(
          'projects',
          {'folder_id': null},
          where: 'id = ?',
          whereArgs: [p.id],
        );
      }
    }
    _changed();
  }

  ProjectFolder newFolder(String name, {String? parentId, int? color}) {
    final t = nowMs();
    return ProjectFolder(
      id: newId(),
      name: name,
      parentId: parentId,
      color: color,
      sortOrder: _folders.length + 1,
      createdAt: t,
      updatedAt: t,
    );
  }

  // ---------------- REST outbox (requests that are not plain synced rows) ----------------
  /// Queues a POST for the next sync (kept in SQLite: survives an app kill and offline periods).
  Future<void> enqueueRequest(String path, Map<String, dynamic> body) async {
    final raw = await db.kvGet('outbox');
    final list = raw == null ? <dynamic>[] : (jsonDecode(raw) as List);
    list.add({'id': newId(), 'path': path, 'body': body, 'at': nowMs()});
    await db.kvSet('outbox', jsonEncode(list));
  }

  // ---------------- timers & time log ----------------
  TimeEntry? runningTimer() => _timeEntries
      .where(
        (e) =>
            e.running &&
            !e.deleted &&
            (myPersonId == null ||
                e.personId == null ||
                e.personId == myPersonId),
      )
      .firstOrNull;

  /// Starts a timer on [t]; a timer already running (on any task) is stopped first.
  Future<void> startTimer(Task t) async {
    if (runningTimer() != null) await stopTimer();
    final now = nowMs();
    final e = TimeEntry(
      id: newId(),
      taskId: t.id,
      projectId: t.projectId,
      personId: myPersonId,
      startedAt: now,
      createdAt: now,
      updatedAt: now,
    );
    await db.upsert('time_entries', e.toMap());
    _timeEntries.insert(0, e);
    if (t.status == 'todo') {
      await setStatus(t, 'doing');
    } else {
      _changed();
    }
  }

  Future<void> stopTimer({String? note}) async {
    final e = runningTimer();
    if (e == null) return;
    final now = nowMs();
    e
      ..endedAt = now
      ..seconds = ((now - e.startedAt) ~/ 1000).clamp(0, 1 << 31)
      ..note = (note ?? '').trim().isEmpty ? e.note : note!.trim()
      ..updatedAt = now;
    await db.upsert('time_entries', e.toMap());
    final t = task(e.taskId);
    await log(
      t?.projectId,
      e.taskId,
      'time_logged',
      '${(e.seconds / 60).round()} min${e.note == null ? '' : ' — ${e.note}'}',
    );
    _changed();
  }

  /// Adds a finished time entry by hand.
  Future<void> logTime(Task t, int seconds, {String? note, int? at}) async {
    final now = nowMs();
    final end = at ?? now;
    final e = TimeEntry(
      id: newId(),
      taskId: t.id,
      projectId: t.projectId,
      personId: myPersonId,
      startedAt: end - seconds * 1000,
      endedAt: end,
      seconds: seconds,
      note: note,
      createdAt: now,
      updatedAt: now,
    );
    await db.upsert('time_entries', e.toMap());
    _timeEntries.insert(0, e);
    _changed();
  }

  /// Adds a finished time entry of [seconds] to a task (manual log).
  Future<void> addTimeEntry(String taskId, int seconds, {String? note}) async {
    final t = task(taskId);
    if (t == null) throw ArgumentError('task not found');
    await logTime(t, seconds, note: note);
  }

  List<TimeEntry> timeEntries(String taskId) =>
      _timeEntries.where((e) => e.taskId == taskId && !e.deleted).toList();

  /// Seconds logged on a task on this device's view (entries incl. a running timer); the server total is
  /// [Task.timeSpentSec].
  int trackedSeconds(String taskId) =>
      timeEntries(taskId).fold(0, (s, e) => s + e.elapsedSec(clock()));

  // ---------------- comments ----------------
  List<TaskComment> comments(String taskId) =>
      _comments.where((c) => c.taskId == taskId && !c.deleted).toList();

  Future<TaskComment> addComment(
    String taskId,
    String body, {
    String kind = 'text',
    String? attachmentId,
  }) async {
    final now = nowMs();
    final c = TaskComment(
      id: newId(),
      taskId: taskId,
      projectId: task(taskId)?.projectId,
      body: body,
      kind: kind,
      attachmentId: attachmentId,
      authorId: myPersonId,
      authorName: userName,
      createdAt: now,
      updatedAt: now,
    );
    await db.upsert('task_comments', c.toMap());
    _comments.add(c);
    _changed();
    return c;
  }

  Future<void> deleteComment(TaskComment c) async {
    c
      ..deleted = true
      ..updatedAt = nowMs();
    await db.upsert('task_comments', c.toMap());
    _comments.remove(c);
    _changed();
  }

  // ---------------- dependencies ----------------
  /// What [taskId] waits for.
  List<TaskLink> links(String taskId) =>
      _links.where((l) => l.taskId == taskId && !l.deleted).toList();

  /// Tasks that wait for [taskId].
  List<TaskLink> dependents(String taskId) =>
      _links.where((l) => l.dependsOnId == taskId && !l.deleted).toList();

  bool _reaches(String from, String to) {
    final seen = <String>{};
    final stack = [from];
    while (stack.isNotEmpty) {
      final x = stack.removeLast();
      if (x == to) return true;
      if (!seen.add(x)) continue;
      stack.addAll(links(x).map((l) => l.dependsOnId));
    }
    return false;
  }

  /// [taskId] waits for [dependsOnId]. Self links, duplicates and cycles are refused (ArgumentError).
  Future<void> addLink(
    String taskId,
    String dependsOnId, {
    int lagDays = 0,
  }) async {
    if (taskId == dependsOnId) {
      throw ArgumentError('a task cannot wait for itself');
    }
    if (links(taskId).any((l) => l.dependsOnId == dependsOnId)) return;
    if (_reaches(dependsOnId, taskId)) {
      throw ArgumentError('this dependency would make a cycle');
    }
    final now = nowMs();
    final l = TaskLink(
      id: newId(),
      taskId: taskId,
      dependsOnId: dependsOnId,
      projectId: task(taskId)?.projectId,
      lagDays: lagDays,
      createdAt: now,
      updatedAt: now,
    );
    await db.upsert('task_links', l.toMap());
    _links.add(l);
    _changed();
  }

  Future<void> removeLink(String linkId) async {
    final l = _links.where((x) => x.id == linkId).firstOrNull;
    if (l == null) return;
    l
      ..deleted = true
      ..updatedAt = nowMs();
    await db.upsert('task_links', l.toMap());
    _links.remove(l);
    _changed();
  }

  /// True when an upstream task this one waits for is still open.
  bool isWaiting(String taskId) => links(taskId).any((l) {
    final up = task(l.dependsOnId);
    return up != null && !up.isClosed;
  });

  // ---------------- templates ----------------
  List<TaskTemplate> templates() => List.unmodifiable(_templates);

  Future<void> saveTemplate(TaskTemplate tpl) async {
    tpl.updatedAt = nowMs();
    if (tpl.createdAt == 0) tpl.createdAt = tpl.updatedAt;
    await db.upsert('task_templates', tpl.toMap());
    _templates.removeWhere((x) => x.id == tpl.id);
    if (!tpl.deleted) _templates.add(tpl);
    _changed();
  }

  /// Creates the task (+ sub-tasks + checklist) described by a template — locally, so it works offline.
  /// Returns the new task ids (the main task first).
  Future<List<String>> applyTemplate(
    String templateId, {
    String? projectId,
    int? dueAt,
  }) async {
    final tpl = _templates.where((x) => x.id == templateId).firstOrNull;
    if (tpl == null) throw ArgumentError('template not found');
    final b = tpl.body;
    final now = nowMs();
    final pid = projectId ?? tpl.projectId;
    int? daysFrom(int? base, Object? days) {
      final d = days is num ? days.toInt() : int.tryParse('${days ?? ''}');
      if (d == null) return null;
      return (base ?? _startOfDay(now) + _day - 60000) + d * _day;
    }

    final due = dueAt ?? daysFrom(null, b['due_offset_days']);
    final main = await addTask(
      title: (b['title'] ?? tpl.name).toString(),
      projectId: pid,
      description: b['description'] as String?,
      priority: ((b['priority'] as num?)?.toInt() ?? 1).clamp(0, 3),
      dueAt: due,
      source: 'template',
      kind: pid == null ? 'general' : 'project',
    );
    main
      ..templateId = tpl.id
      ..tags = tagList(b['tags'])
      ..checklist = [
        for (final c in ChecklistItem.listFrom(b['checklist']))
          ChecklistItem(id: newChecklistId(), t: c.t),
      ]
      ..assigneeIds = intList(b['assignee_ids']) ?? []
      ..assignMode = (b['assign_mode'] ?? 'first').toString()
      ..visibility = (b['visibility'] ?? 'private').toString()
      ..remindOffsets = intList(b['remind_offsets'])
      ..recurrence = jsonMap(b['recurrence']);
    if (main.assigneeIds.isNotEmpty) main.assignedById = myPersonId;
    _normalize(main);
    await saveTask(main, logDetails: '${tpl.name} → ${main.title}');
    final ids = [main.id];
    for (final s in (b['subtasks'] as List? ?? const []).whereType<Map>()) {
      final sub = await addTask(
        title: (s['title'] ?? '').toString(),
        projectId: pid,
        parentId: main.id,
        dueAt: daysFrom(due, s['offset_days']) ?? due,
        source: 'template',
        kind: main.kind,
      );
      sub
        ..templateId = tpl.id
        ..visibility = main.visibility
        ..assigneeIds = intList(s['assignee_ids']) ?? [];
      if (sub.assigneeIds.isNotEmpty) sub.assignedById = myPersonId;
      _normalize(sub);
      await db.upsert('tasks', sub.toMap());
      ids.add(sub.id);
    }
    _changed();
    return ids;
  }

  // ---------------- inbox capture (app, widget, share) ----------------
  /// Saves a quick capture into the inbox (kind inbox). Voice/photo files go through the upload queue; a voice note
  /// then follows the existing voice → AI flow on the server, which later assigns the project/task.
  Future<Task> captureInbox({
    String? text,
    String source = 'widget',
    String? title,
  }) async {
    final body = (text ?? '').trim();
    final firstLine = body.split('\n').first;
    return addTask(
      title:
          title ??
          (firstLine.length > 120
              ? '${firstLine.substring(0, 120)}…'
              : firstLine),
      description: body.contains('\n') || body.length > 120 ? body : null,
      source: source,
      kind: 'inbox',
    );
  }

  // ---------------- attachments ----------------
  Future<void> saveAttachmentLocal(Attachment a) async {
    await db.upsert('attachments', {
      'id': a.id,
      'task_id': a.taskId,
      'kind': a.kind,
      'file_name': a.fileName,
      'mime': a.mime,
      'size': a.size,
      'phone': a.phone,
      'stored_path': a.storedPath,
      'local_path': a.localPath,
      'created_at': a.createdAt,
      'updated_at': a.updatedAt,
      'deleted': a.deleted ? 1 : 0,
    });
    _changed();
  }
}
