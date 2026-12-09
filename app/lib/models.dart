import 'dart:convert';

// Plain data classes mirroring the local SQLite / server tables.

int nowMs() => DateTime.now().millisecondsSinceEpoch;

class Project {
  String id;
  String name;
  String? description;
  String type; // general | engineering | software | skill | other
  int? color;
  String status; // active | archived
  String? brief;
  int? briefUpdatedAt;
  String? briefAuthor;
  String? code;
  String? clientCode;
  String? clientName;

  /// Project profile (شناسنامه) as JSON text: companies, people, address, phone, email, location, capacity, notes.
  String? profile;
  String fileView;

  /// 1.7: project folder (project_folders.id), manual order (ascending) and pin to top.
  String? folderId;
  int sortOrder;
  bool pinned;
  int createdAt;
  int updatedAt;
  bool deleted;

  Project({
    required this.id,
    required this.name,
    this.description,
    this.type = 'general',
    this.color,
    this.status = 'active',
    this.brief,
    this.briefUpdatedAt,
    this.briefAuthor,
    this.code,
    this.clientCode,
    this.clientName,
    this.profile,
    this.fileView = 'auto',
    this.folderId,
    this.sortOrder = 0,
    this.pinned = false,
    required this.createdAt,
    required this.updatedAt,
    this.deleted = false,
  });

  factory Project.fromMap(Map<String, Object?> m) => Project(
    id: m['id'] as String,
    name: (m['name'] ?? '') as String,
    description: m['description'] as String?,
    type: (m['type'] ?? 'general') as String,
    color: _int(m['color']),
    status: (m['status'] ?? 'active') as String,
    brief: m['brief'] as String?,
    briefUpdatedAt: _int(m['brief_updated_at']),
    briefAuthor: m['brief_author'] as String?,
    code: m['code'] as String?,
    clientCode: m['client_code'] as String?,
    clientName: m['client_name'] as String?,
    fileView: (m['file_view'] ?? 'auto') as String,
    profile: m['profile'] is String
        ? m['profile'] as String
        : (m['profile'] == null ? null : jsonEncode(m['profile'])),
    folderId: m['folder_id'] as String?,
    sortOrder: _int(m['sort_order']) ?? 0,
    pinned: _bool(m['pinned']),
    createdAt: _int(m['created_at']) ?? 0,
    updatedAt: _int(m['updated_at']) ?? 0,
    deleted: (_int(m['deleted']) ?? 0) == 1,
  );

  Map<String, dynamic> get profileMap {
    try {
      final d = profile == null ? null : jsonDecode(profile!);
      return d is Map<String, dynamic> ? d : <String, dynamic>{};
    } catch (_) {
      return <String, dynamic>{};
    }
  }

  Map<String, Object?> toMap() => {
    'id': id,
    'name': name,
    'description': description,
    'type': type,
    'color': color,
    'status': status,
    'brief': brief,
    'brief_updated_at': briefUpdatedAt,
    'brief_author': briefAuthor,
    'code': code,
    'client_code': clientCode,
    'client_name': clientName,
    'profile': profile,
    'file_view': fileView,
    'folder_id': folderId,
    'sort_order': sortOrder,
    'pinned': pinned ? 1 : 0,
    'created_at': createdAt,
    'updated_at': updatedAt,
    'deleted': deleted ? 1 : 0,
  };
}

class Task {
  String id;
  String? projectId;
  String? parentId;
  String title;
  String? description;
  String status; // todo | doing | blocked | review | done | cancelled
  int priority; // 0 low, 1 normal, 2 high, 3 urgent
  int? dueAt;
  String source; // manual | call | sms | share | audio
  String? sourceRef;
  int sortOrder;
  String? assigneeType;
  String? assigneeName;
  int? claimedUntil;
  String? result;
  String? createdBy;
  int? descChangedAt;
  int? processedAt;
  int? completedAt;
  int createdAt;
  int updatedAt;
  bool deleted;
  // Server-managed (AI review flow); kept locally, ignored by the server on push.
  String? reviewState; // pending | approved | rejected
  String? reviewBy;
  String? reviewNote;
  String? aiKind;
  String? doneBy;

  // ---- 1.7 task manager ----
  /// inbox (unsorted, no project) · general (no project, a real task) · project
  String kind;

  /// General tasks: private (creator, assignees, watchers) · team (every member).
  String visibility;

  /// People (users.id). AIs keep using assigneeType/assigneeName.
  List<int> assigneeIds;

  /// first: the first assignee who finishes closes it · all: each assignee must finish (doneIds).
  String assignMode;
  List<int> doneIds;
  List<int> watcherIds;
  int? createdById;
  int? assignedById;
  int? startAt;
  int? estimateMin;
  bool starred;
  String? blockedReason;

  /// {"freq":"daily|weekly|monthly|interval","every":1,"weekdays":[0..6],"month_day":1..31,"mode":"calendar|completion","until":ms,"count":n}
  Map<String, dynamic>? recurrence;
  String? recurFromId;

  /// Minutes before due_at; null = the person's default.
  List<int>? remindOffsets;
  int? remindAt;
  List<ChecklistItem> checklist;
  List<String> tags;
  String? templateId;

  // Server-managed (read-only locally; ignored by the server on push).
  int timeSpentSec;
  String? gcalEventId;
  int? delayRisk;

  Task({
    required this.id,
    this.projectId,
    this.parentId,
    required this.title,
    this.description,
    this.status = 'todo',
    this.priority = 1,
    this.dueAt,
    this.source = 'manual',
    this.sourceRef,
    this.sortOrder = 0,
    this.assigneeType,
    this.assigneeName,
    this.claimedUntil,
    this.result,
    this.createdBy,
    this.descChangedAt,
    this.processedAt,
    this.completedAt,
    required this.createdAt,
    required this.updatedAt,
    this.deleted = false,
    this.reviewState,
    this.reviewBy,
    this.reviewNote,
    this.aiKind,
    this.doneBy,
    String? kind,
    this.visibility = 'private',
    List<int>? assigneeIds,
    this.assignMode = 'first',
    List<int>? doneIds,
    List<int>? watcherIds,
    this.createdById,
    this.assignedById,
    this.startAt,
    this.estimateMin,
    this.starred = false,
    this.blockedReason,
    this.recurrence,
    this.recurFromId,
    this.remindOffsets,
    this.remindAt,
    List<ChecklistItem>? checklist,
    List<String>? tags,
    this.templateId,
    this.timeSpentSec = 0,
    this.gcalEventId,
    this.delayRisk,
  }) : kind = kind ?? (projectId == null ? 'inbox' : 'project'),
       assigneeIds = assigneeIds ?? [],
       doneIds = doneIds ?? [],
       watcherIds = watcherIds ?? [],
       checklist = checklist ?? [],
       tags = tags ?? [];

  bool get isDone => status == 'done';
  bool get inReview => status == 'review';
  bool get isCancelled => status == 'cancelled';
  bool get isBlocked => status == 'blocked';

  /// Finished or cancelled: no longer counts as open work.
  bool get isClosed => status == 'done' || status == 'cancelled';
  bool get isInbox => kind == 'inbox';
  bool get isGeneral => kind == 'general';

  /// Columns the server owns: never sent as local edits (the server ignores them anyway).
  static const serverManaged = {
    'time_spent_sec',
    'gcal_event_id',
    'delay_risk',
    'claimed_until',
    'processed_at',
    'review_state',
    'review_by',
    'review_note',
    'ai_kind',
    'done_by',
  };

  factory Task.fromMap(Map<String, Object?> m) => Task(
    id: m['id'] as String,
    projectId: m['project_id'] as String?,
    parentId: m['parent_id'] as String?,
    title: (m['title'] ?? '') as String,
    description: m['description'] as String?,
    status: (m['status'] ?? 'todo') as String,
    priority: _int(m['priority']) ?? 1,
    dueAt: _int(m['due_at']),
    source: (m['source'] ?? 'manual') as String,
    sourceRef: m['source_ref'] as String?,
    sortOrder: _int(m['sort_order']) ?? 0,
    assigneeType: m['assignee_type'] as String?,
    assigneeName: m['assignee_name'] as String?,
    claimedUntil: _int(m['claimed_until']),
    result: m['result'] as String?,
    createdBy: m['created_by'] as String?,
    descChangedAt: _int(m['desc_changed_at']),
    processedAt: _int(m['processed_at']),
    completedAt: _int(m['completed_at']),
    createdAt: _int(m['created_at']) ?? 0,
    updatedAt: _int(m['updated_at']) ?? 0,
    deleted: (_int(m['deleted']) ?? 0) == 1,
    reviewState: m['review_state'] as String?,
    reviewBy: m['review_by'] as String?,
    reviewNote: m['review_note'] as String?,
    aiKind: m['ai_kind'] as String?,
    doneBy: m['done_by'] as String?,
    kind: m['kind'] as String?,
    visibility: (m['visibility'] ?? 'private') as String,
    assigneeIds: intList(m['assignee_ids']) ?? [],
    assignMode: (m['assign_mode'] ?? 'first') as String,
    doneIds: intList(m['done_ids']) ?? [],
    watcherIds: intList(m['watcher_ids']) ?? [],
    createdById: _int(m['created_by_id']),
    assignedById: _int(m['assigned_by_id']),
    startAt: _int(m['start_at']),
    estimateMin: _int(m['estimate_min']),
    starred: _bool(m['starred']),
    blockedReason: m['blocked_reason'] as String?,
    recurrence: jsonMap(m['recurrence']),
    recurFromId: m['recur_from_id'] as String?,
    remindOffsets: intList(m['remind_offsets']),
    remindAt: _int(m['remind_at']),
    checklist: ChecklistItem.listFrom(m['checklist']),
    tags: tagList(m['tags']),
    templateId: m['template_id'] as String?,
    timeSpentSec: _int(m['time_spent_sec']) ?? 0,
    gcalEventId: m['gcal_event_id'] as String?,
    delayRisk: _int(m['delay_risk']),
  );

  Map<String, Object?> toMap() => {
    'id': id,
    'project_id': projectId,
    'parent_id': parentId,
    'title': title,
    'description': description,
    'status': status,
    'priority': priority,
    'due_at': dueAt,
    'source': source,
    'source_ref': sourceRef,
    'sort_order': sortOrder,
    'assignee_type': assigneeType,
    'assignee_name': assigneeName,
    'claimed_until': claimedUntil,
    'result': result,
    'created_by': createdBy,
    'desc_changed_at': descChangedAt,
    'processed_at': processedAt,
    'completed_at': completedAt,
    'created_at': createdAt,
    'updated_at': updatedAt,
    'deleted': deleted ? 1 : 0,
    'review_state': reviewState,
    'review_by': reviewBy,
    'review_note': reviewNote,
    'ai_kind': aiKind,
    'done_by': doneBy,
    'kind': kind,
    'visibility': visibility,
    'assignee_ids': assigneeIds.isEmpty ? null : jsonEncode(assigneeIds),
    'assign_mode': assignMode,
    'done_ids': doneIds.isEmpty ? null : jsonEncode(doneIds),
    'watcher_ids': watcherIds.isEmpty ? null : jsonEncode(watcherIds),
    'created_by_id': createdById,
    'assigned_by_id': assignedById,
    'start_at': startAt,
    'estimate_min': estimateMin,
    'starred': starred ? 1 : 0,
    'blocked_reason': blockedReason,
    'recurrence': recurrence == null ? null : jsonEncode(recurrence),
    'recur_from_id': recurFromId,
    'remind_offsets': remindOffsets == null ? null : jsonEncode(remindOffsets),
    'remind_at': remindAt,
    'checklist': checklist.isEmpty
        ? null
        : jsonEncode([for (final c in checklist) c.toJson()]),
    'tags': tags.isEmpty ? null : tags.join(','),
    'template_id': templateId,
    'time_spent_sec': timeSpentSec,
    'gcal_event_id': gcalEventId,
    'delay_risk': delayRisk,
  };
}

class Contact {
  String id;
  String projectId;
  String name;
  String phone;
  String? role;
  int createdAt;
  int updatedAt;
  bool deleted;

  Contact({
    required this.id,
    required this.projectId,
    required this.name,
    required this.phone,
    this.role,
    required this.createdAt,
    required this.updatedAt,
    this.deleted = false,
  });

  factory Contact.fromMap(Map<String, Object?> m) => Contact(
    id: m['id'] as String,
    projectId: m['project_id'] as String,
    name: (m['name'] ?? '') as String,
    phone: (m['phone'] ?? '') as String,
    role: m['role'] as String?,
    createdAt: _int(m['created_at']) ?? 0,
    updatedAt: _int(m['updated_at']) ?? 0,
    deleted: (_int(m['deleted']) ?? 0) == 1,
  );

  Map<String, Object?> toMap() => {
    'id': id,
    'project_id': projectId,
    'name': name,
    'phone': phone,
    'role': role,
    'created_at': createdAt,
    'updated_at': updatedAt,
    'deleted': deleted ? 1 : 0,
  };
}

class HistoryEntry {
  String id;
  String? projectId;
  String? taskId;
  String action;
  String? details;
  String? actorType;
  String? actorName;
  int createdAt;

  HistoryEntry({
    required this.id,
    this.projectId,
    this.taskId,
    required this.action,
    this.details,
    this.actorType,
    this.actorName,
    required this.createdAt,
  });

  factory HistoryEntry.fromMap(Map<String, Object?> m) => HistoryEntry(
    id: m['id'] as String,
    projectId: m['project_id'] as String?,
    taskId: m['task_id'] as String?,
    action: (m['action'] ?? '') as String,
    details: m['details'] as String?,
    actorType: m['actor_type'] as String?,
    actorName: m['actor_name'] as String?,
    createdAt: _int(m['created_at']) ?? 0,
  );

  Map<String, Object?> toMap() => {
    'id': id,
    'project_id': projectId,
    'task_id': taskId,
    'action': action,
    'details': details,
    'actor_type': actorType,
    'actor_name': actorName,
    'created_at': createdAt,
    'updated_at': createdAt,
    'deleted': 0,
  };
}

class Attachment {
  String id;
  String? taskId;
  String kind; // audio | file
  String? fileName;
  String? mime;
  int? size;
  String? phone;
  String? storedPath; // set by server once uploaded
  String? localPath;
  int createdAt;
  int updatedAt;
  bool deleted;

  Attachment({
    required this.id,
    this.taskId,
    this.kind = 'file',
    this.fileName,
    this.mime,
    this.size,
    this.phone,
    this.storedPath,
    this.localPath,
    required this.createdAt,
    required this.updatedAt,
    this.deleted = false,
  });

  factory Attachment.fromMap(Map<String, Object?> m) => Attachment(
    id: m['id'] as String,
    taskId: m['task_id'] as String?,
    kind: (m['kind'] ?? 'file') as String,
    fileName: m['file_name'] as String?,
    mime: m['mime'] as String?,
    size: _int(m['size']),
    phone: m['phone'] as String?,
    storedPath: m['stored_path'] as String?,
    localPath: m['local_path'] as String?,
    createdAt: _int(m['created_at']) ?? 0,
    updatedAt: _int(m['updated_at']) ?? 0,
    deleted: (_int(m['deleted']) ?? 0) == 1,
  );
}

class Memory {
  String id;
  String? projectId;
  String kind; // fact | decision | preference | note | summary | instruction
  String content;
  String? tags;
  String source;
  String? author;
  bool pinned;
  int createdAt;
  int updatedAt;
  bool deleted;

  Memory({
    required this.id,
    this.projectId,
    this.kind = 'note',
    required this.content,
    this.tags,
    this.source = 'user',
    this.author,
    this.pinned = false,
    required this.createdAt,
    required this.updatedAt,
    this.deleted = false,
  });

  factory Memory.fromMap(Map<String, Object?> m) => Memory(
    id: m['id'] as String,
    projectId: m['project_id'] as String?,
    kind: (m['kind'] ?? 'note') as String,
    content: (m['content'] ?? '') as String,
    tags: m['tags'] as String?,
    source: (m['source'] ?? 'user') as String,
    author: m['author'] as String?,
    pinned: (_int(m['pinned']) ?? 0) == 1,
    createdAt: _int(m['created_at']) ?? 0,
    updatedAt: _int(m['updated_at']) ?? 0,
    deleted: (_int(m['deleted']) ?? 0) == 1,
  );

  Map<String, Object?> toMap() => {
    'id': id,
    'project_id': projectId,
    'kind': kind,
    'content': content,
    'tags': tags,
    'source': source,
    'author': author,
    'pinned': pinned ? 1 : 0,
    'created_at': createdAt,
    'updated_at': updatedAt,
    'deleted': deleted ? 1 : 0,
  };
}

/// Versioned project file (metadata only; content lives on the server).
class ProjectFile {
  final String id;
  final String projectId;
  final String path;
  final int versionNo;
  final int size;
  final String? mime;
  final String? lockedBy;
  final int? lockedUntil;
  final int updatedAt;
  final String? category;
  final String? docCode;
  final String? clientDocCode;
  final String? docTitle;
  final String? revision;
  final String? docStatus;
  final bool needsReview;
  final String? needsReviewReason;

  ProjectFile.fromMap(Map<String, Object?> m)
    : id = m['id'] as String,
      projectId = m['project_id'] as String,
      path = (m['path'] ?? '') as String,
      versionNo = _int(m['version_no']) ?? 0,
      size = _int(m['size']) ?? 0,
      mime = m['mime'] as String?,
      lockedBy = m['locked_by'] as String?,
      lockedUntil = _int(m['locked_until']),
      updatedAt = _int(m['updated_at']) ?? 0,
      category = m['category'] as String?,
      docCode = m['doc_code'] as String?,
      clientDocCode = m['client_doc_code'] as String?,
      docTitle = m['doc_title'] as String?,
      revision = m['revision'] as String?,
      docStatus = m['doc_status'] as String?,
      needsReview = (_int(m['needs_review']) ?? 0) == 1,
      needsReviewReason = m['needs_review_reason'] as String?;

  bool get isDocument =>
      (docCode ?? '').isNotEmpty || (category ?? 'other') != 'other';

  bool get isLocked =>
      lockedBy != null &&
      (lockedUntil ?? 0) > DateTime.now().millisecondsSinceEpoch;
}

bool _bool(Object? v) =>
    v == true || (v is num && v != 0) || v == '1' || v == 'true';

/// A JSON list of ids stored in a TEXT column ("[1,2]"), or an already decoded list.
List<int>? intList(Object? v) {
  if (v == null) return null;
  Object? d = v;
  if (v is String) {
    if (v.trim().isEmpty) return null;
    try {
      d = jsonDecode(v);
    } catch (_) {
      return null;
    }
  }
  if (d is! List) return null;
  return [for (final x in d) ?_int(x)];
}

/// A JSON object stored in a TEXT column, or an already decoded map.
Map<String, dynamic>? jsonMap(Object? v) {
  if (v == null) return null;
  if (v is Map) return v.cast<String, dynamic>();
  if (v is String && v.trim().isNotEmpty) {
    try {
      final d = jsonDecode(v);
      if (d is Map) return d.cast<String, dynamic>();
    } catch (_) {}
  }
  return null;
}

/// Comma list ("a, b,c") → ["a","b","c"].
List<String> tagList(Object? v) {
  if (v == null) return [];
  if (v is List) {
    return [for (final x in v) x.toString().trim()]
      ..removeWhere((x) => x.isEmpty);
  }
  return v
      .toString()
      .split(',')
      .map((x) => x.trim())
      .where((x) => x.isNotEmpty)
      .toList();
}

int? _int(Object? v) {
  if (v == null) return null;
  if (v is int) return v;
  if (v is num) return v.toInt();
  return int.tryParse(v.toString());
}

// ---------------------------------------------------------------------------
// 1.7 task manager models
// ---------------------------------------------------------------------------

/// One line of a task's checklist: `{"id":"…","t":"text","d":false}`.
class ChecklistItem {
  String id;
  String t;
  bool d;
  ChecklistItem({required this.id, required this.t, this.d = false});

  factory ChecklistItem.fromJson(Map m) => ChecklistItem(
    id: (m['id'] ?? '').toString(),
    t: (m['t'] ?? '').toString(),
    d: _bool(m['d']),
  );
  Map<String, Object?> toJson() => {'id': id, 't': t, 'd': d};

  static List<ChecklistItem> listFrom(Object? v) {
    Object? d = v;
    if (v is String) {
      if (v.trim().isEmpty) return [];
      try {
        d = jsonDecode(v);
      } catch (_) {
        return [];
      }
    }
    if (d is! List) return [];
    return [
      for (final x in d)
        if (x is Map) ChecklistItem.fromJson(x),
    ];
  }
}

/// Someone in the workspace a task can be assigned to (GET /api/people).
class Person {
  final int id;
  final String name;
  final String initials;
  const Person({required this.id, required this.name, this.initials = ''});

  factory Person.fromJson(Map m) {
    final name = (m['name'] ?? m['display_name'] ?? m['username'] ?? '')
        .toString();
    final ini = (m['initials'] ?? '').toString();
    return Person(
      id: _int(m['id'] ?? m['user_id']) ?? 0,
      name: name,
      initials: ini.isNotEmpty ? ini : initialsOf(name),
    );
  }
  Map<String, Object?> toJson() => {
    'id': id,
    'name': name,
    'initials': initials,
  };

  static String initialsOf(String name) => name
      .trim()
      .split(RegExp(r'\s+'))
      .where((x) => x.isNotEmpty)
      .take(2)
      .map((x) => String.fromCharCode(x.runes.first))
      .join();
}

/// Shared columns of every synced row.
abstract class SyncedRow {
  String get id;
  int get createdAt;
  int get updatedAt;
  set updatedAt(int v);
  bool get deleted;
  set deleted(bool v);
  Map<String, Object?> toMap();
}

class ProjectFolder implements SyncedRow {
  @override
  String id;
  String? parentId;
  String name;
  int? color;
  int sortOrder;
  @override
  int createdAt;
  @override
  int updatedAt;
  @override
  bool deleted;

  ProjectFolder({
    required this.id,
    this.parentId,
    required this.name,
    this.color,
    this.sortOrder = 0,
    this.createdAt = 0,
    this.updatedAt = 0,
    this.deleted = false,
  });

  factory ProjectFolder.fromMap(Map<String, Object?> m) => ProjectFolder(
    id: m['id'] as String,
    parentId: m['parent_id'] as String?,
    name: (m['name'] ?? '') as String,
    color: _int(m['color']),
    sortOrder: _int(m['sort_order']) ?? 0,
    createdAt: _int(m['created_at']) ?? 0,
    updatedAt: _int(m['updated_at']) ?? 0,
    deleted: _bool(m['deleted']),
  );

  @override
  Map<String, Object?> toMap() => {
    'id': id,
    'parent_id': parentId,
    'name': name,
    'color': color,
    'sort_order': sortOrder,
    'created_at': createdAt,
    'updated_at': updatedAt,
    'deleted': deleted ? 1 : 0,
  };
}

class TaskComment implements SyncedRow {
  @override
  String id;
  String taskId;
  String? projectId;
  String? body;
  String kind; // text | voice | photo
  String? attachmentId;
  int? authorId;
  String? authorName;
  @override
  int createdAt;
  @override
  int updatedAt;
  @override
  bool deleted;

  TaskComment({
    required this.id,
    required this.taskId,
    this.projectId,
    this.body,
    this.kind = 'text',
    this.attachmentId,
    this.authorId,
    this.authorName,
    required this.createdAt,
    required this.updatedAt,
    this.deleted = false,
  });

  factory TaskComment.fromMap(Map<String, Object?> m) => TaskComment(
    id: m['id'] as String,
    taskId: (m['task_id'] ?? '') as String,
    projectId: m['project_id'] as String?,
    body: m['body'] as String?,
    kind: (m['kind'] ?? 'text') as String,
    attachmentId: m['attachment_id'] as String?,
    authorId: _int(m['author_id']),
    authorName: m['author_name'] as String?,
    createdAt: _int(m['created_at']) ?? 0,
    updatedAt: _int(m['updated_at']) ?? 0,
    deleted: _bool(m['deleted']),
  );

  @override
  Map<String, Object?> toMap() => {
    'id': id,
    'task_id': taskId,
    'project_id': projectId,
    'body': body,
    'kind': kind,
    'attachment_id': attachmentId,
    'author_id': authorId,
    'author_name': authorName,
    'created_at': createdAt,
    'updated_at': updatedAt,
    'deleted': deleted ? 1 : 0,
  };
}

class TimeEntry implements SyncedRow {
  @override
  String id;
  String taskId;
  String? projectId;
  int? personId;
  int startedAt;

  /// null = the timer is running.
  int? endedAt;
  int seconds;
  String? note;
  @override
  int createdAt;
  @override
  int updatedAt;
  @override
  bool deleted;

  TimeEntry({
    required this.id,
    required this.taskId,
    this.projectId,
    this.personId,
    required this.startedAt,
    this.endedAt,
    this.seconds = 0,
    this.note,
    required this.createdAt,
    required this.updatedAt,
    this.deleted = false,
  });

  bool get running => endedAt == null;

  /// Seconds so far (a running timer counts up to now).
  int elapsedSec([int? now]) {
    if (!running) return seconds;
    final s = ((now ?? nowMs()) - startedAt) ~/ 1000;
    return s < 0 ? 0 : s;
  }

  factory TimeEntry.fromMap(Map<String, Object?> m) => TimeEntry(
    id: m['id'] as String,
    taskId: (m['task_id'] ?? '') as String,
    projectId: m['project_id'] as String?,
    personId: _int(m['person_id']),
    startedAt: _int(m['started_at']) ?? 0,
    endedAt: _int(m['ended_at']),
    seconds: _int(m['seconds']) ?? 0,
    note: m['note'] as String?,
    createdAt: _int(m['created_at']) ?? 0,
    updatedAt: _int(m['updated_at']) ?? 0,
    deleted: _bool(m['deleted']),
  );

  @override
  Map<String, Object?> toMap() => {
    'id': id,
    'task_id': taskId,
    'project_id': projectId,
    'person_id': personId,
    'started_at': startedAt,
    'ended_at': endedAt,
    'seconds': seconds,
    'note': note,
    'created_at': createdAt,
    'updated_at': updatedAt,
    'deleted': deleted ? 1 : 0,
  };
}

/// task_id waits for depends_on_id (+ lag_days).
class TaskLink implements SyncedRow {
  @override
  String id;
  String taskId;
  String dependsOnId;
  String? projectId;
  int lagDays;
  @override
  int createdAt;
  @override
  int updatedAt;
  @override
  bool deleted;

  TaskLink({
    required this.id,
    required this.taskId,
    required this.dependsOnId,
    this.projectId,
    this.lagDays = 0,
    required this.createdAt,
    required this.updatedAt,
    this.deleted = false,
  });

  factory TaskLink.fromMap(Map<String, Object?> m) => TaskLink(
    id: m['id'] as String,
    taskId: (m['task_id'] ?? '') as String,
    dependsOnId: (m['depends_on_id'] ?? '') as String,
    projectId: m['project_id'] as String?,
    lagDays: _int(m['lag_days']) ?? 0,
    createdAt: _int(m['created_at']) ?? 0,
    updatedAt: _int(m['updated_at']) ?? 0,
    deleted: _bool(m['deleted']),
  );

  @override
  Map<String, Object?> toMap() => {
    'id': id,
    'task_id': taskId,
    'depends_on_id': dependsOnId,
    'project_id': projectId,
    'lag_days': lagDays,
    'created_at': createdAt,
    'updated_at': updatedAt,
    'deleted': deleted ? 1 : 0,
  };
}

/// Reusable task: body = {"title","description","priority","tags","checklist":[…],"subtasks":[{"title","offset_days",
/// "assignee_ids"}],"due_offset_days","remind_offsets","recurrence","assignee_ids","assign_mode","visibility"}.
class TaskTemplate implements SyncedRow {
  @override
  String id;
  String? projectId;
  String name;
  Map<String, dynamic> body;
  @override
  int createdAt;
  @override
  int updatedAt;
  @override
  bool deleted;

  TaskTemplate({
    required this.id,
    this.projectId,
    required this.name,
    Map<String, dynamic>? body,
    this.createdAt = 0,
    this.updatedAt = 0,
    this.deleted = false,
  }) : body = body ?? {};

  factory TaskTemplate.fromMap(Map<String, Object?> m) => TaskTemplate(
    id: m['id'] as String,
    projectId: m['project_id'] as String?,
    name: (m['name'] ?? '') as String,
    body: jsonMap(m['body']) ?? {},
    createdAt: _int(m['created_at']) ?? 0,
    updatedAt: _int(m['updated_at']) ?? 0,
    deleted: _bool(m['deleted']),
  );

  @override
  Map<String, Object?> toMap() => {
    'id': id,
    'project_id': projectId,
    'name': name,
    'body': jsonEncode(body),
    'created_at': createdAt,
    'updated_at': updatedAt,
    'deleted': deleted ? 1 : 0,
  };
}
