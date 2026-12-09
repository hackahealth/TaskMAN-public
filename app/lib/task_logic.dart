// Pure task rules shared by the 1.7 dashboard, kanban, Eisenhower and calendar views (no Flutter, no I/O).

import 'models.dart';
import 'store17.dart';

const taskStatuses = ['todo', 'doing', 'blocked', 'review', 'done', 'cancelled'];
const priorityMax = 3;

bool isOpenTask(Task t) => t.status != 'done' && t.status != 'cancelled' && !t.deleted;

DateTime dayStart(DateTime d) => DateTime(d.year, d.month, d.day);

/// Saturday 00:00 of the week containing [d] (weeks start on Saturday).
DateTime weekStart(DateTime d) => dayStart(d).subtract(Duration(days: satIndex(d)));

/// 0 = Saturday … 6 = Friday.
int satIndex(DateTime d) => (d.weekday + 1) % 7;

/// A due time at exactly 00:00 is a whole-day due date: it is overdue only after that day ends.
bool isDateOnly(int ms) {
  final d = DateTime.fromMillisecondsSinceEpoch(ms);
  return d.hour == 0 && d.minute == 0 && d.second == 0;
}

bool isOverdue(Task t, {DateTime? now}) {
  if (t.dueAt == null || !isOpenTask(t)) return false;
  final n = now ?? DateTime.now();
  final limit = isDateOnly(t.dueAt!) ? dayStart(n).millisecondsSinceEpoch : n.millisecondsSinceEpoch;
  return t.dueAt! < limit;
}

bool isDueOn(Task t, DateTime day) {
  if (t.dueAt == null) return false;
  final s = dayStart(day).millisecondsSinceEpoch;
  final e = dayStart(day).add(const Duration(days: 1)).millisecondsSinceEpoch;
  return t.dueAt! >= s && t.dueAt! < e;
}

/// Eisenhower rules (contract): urgent = due within 2 days or priority 3; important = priority >= 2 or starred.
bool isUrgent(Task t, {DateTime? now}) {
  if (t.priority >= 3) return true;
  if (t.dueAt == null) return false;
  final n = now ?? DateTime.now();
  return t.dueAt! <= dayStart(n).add(const Duration(days: 3)).millisecondsSinceEpoch - 1;
}

bool isImportant(Task t) => t.priority >= 2 || t.starred;

String eisenhowerQuadrant(Task t, {DateTime? now}) {
  final u = isUrgent(t, now: now), i = isImportant(t);
  if (u && i) return 'do';
  if (i) return 'plan';
  if (u) return 'delegate';
  return 'drop';
}

/// Changes priority / star so the task lands in [quadrant] (the inverse of [eisenhowerQuadrant]).
/// do → priority 3 · plan → priority 2 (and due pushed out of the 2-day window is NOT touched) ·
/// delegate → priority 1, not starred, due by tomorrow when it has none in the window · drop → priority 0, not starred.
void moveToQuadrant(Task t, String quadrant, {DateTime? now}) {
  final n = now ?? DateTime.now();
  switch (quadrant) {
    case 'do':
      t.priority = 3;
    case 'plan':
      t.priority = 2;
    case 'delegate':
      t.priority = 1;
      t.starred = false;
      if (!isUrgent(t, now: n)) {
        t.dueAt = dayStart(n).add(const Duration(days: 1)).millisecondsSinceEpoch;
      }
    case 'drop':
      t.priority = 0;
      t.starred = false;
  }
}

/// Important ordering (contract): overdue → priority desc → due asc → starred.
int importantCompare(Task a, Task b, {DateTime? now}) {
  final oa = isOverdue(a, now: now) ? 0 : 1, ob = isOverdue(b, now: now) ? 0 : 1;
  if (oa != ob) return oa - ob;
  if (a.priority != b.priority) return b.priority - a.priority;
  final da = a.dueAt ?? 1 << 52, db = b.dueAt ?? 1 << 52;
  if (da != db) return da.compareTo(db);
  final sa = a.starred ? 0 : 1, sb = b.starred ? 0 : 1;
  return sa - sb;
}

/// True when the task concerns [me]: assigned to me, or unassigned and created by me (or by nobody known).
bool isMine(Task t, int? me) {
  if (t.assigneeIds.isNotEmpty) return me != null && t.assigneeIds.contains(me);
  return t.createdById == null || t.createdById == me;
}

/// Filters used by the dashboard (and saved as named views).
class TaskFilter {
  String? projectId;
  int? assignee;
  int? priorityMin;
  String? tag;
  int? dueFrom;
  int? dueTo;
  String? status;
  TaskFilter({this.projectId, this.assignee, this.priorityMin, this.tag, this.dueFrom, this.dueTo, this.status});

  bool get isEmpty =>
      projectId == null && assignee == null && priorityMin == null && tag == null && dueFrom == null && dueTo == null && status == null;

  bool matches(Task t) {
    if (projectId != null && t.projectId != projectId) return false;
    if (assignee != null && !t.assigneeIds.contains(assignee)) return false;
    if (priorityMin != null && t.priority < priorityMin!) return false;
    if (tag != null && !t.tags.contains(tag)) return false;
    if (dueFrom != null && (t.dueAt == null || t.dueAt! < dueFrom!)) return false;
    if (dueTo != null && (t.dueAt == null || t.dueAt! > dueTo!)) return false;
    if (status != null && t.status != status) return false;
    return true;
  }

  Map<String, dynamic> toJson() => {
    'project_id': projectId,
    'assignee': assignee,
    'priority_min': priorityMin,
    'tag': tag,
    'due_from': dueFrom,
    'due_to': dueTo,
    'status': status,
  };

  factory TaskFilter.fromJson(Map<String, dynamic> m) => TaskFilter(
    projectId: m['project_id'] as String?,
    assignee: (m['assignee'] as num?)?.toInt(),
    priorityMin: (m['priority_min'] as num?)?.toInt(),
    tag: m['tag'] as String?,
    dueFrom: (m['due_from'] as num?)?.toInt(),
    dueTo: (m['due_to'] as num?)?.toInt(),
    status: m['status'] as String?,
  );

  TaskFilter copy() => TaskFilter.fromJson(toJson());
}
