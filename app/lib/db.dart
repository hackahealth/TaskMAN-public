import 'dart:convert';

import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:path/path.dart' as p;
import 'package:path_provider/path_provider.dart';
import 'package:sqflite/sqflite.dart';
import 'package:sqflite_common_ffi_web/sqflite_ffi_web.dart';

/// Local SQLite store. Every synced table has `dirty` = 1 until pushed to the server.
class AppDb {
  AppDb._(this.db);
  final Database db;

  /// Set when a schema upgrade needs a full pull from the server (sync cursor back to 0).
  static bool _resetCursor = false;
  static bool takeResetCursor() {
    final r = _resetCursor;
    _resetCursor = false;
    return r;
  }

  /// Tables pushed to the server (files are server-managed and only pulled).
  static const pushTables = [
    'projects',
    'tasks',
    'contacts',
    'history',
    'memories',
    'attachments',
    // 1.7
    'project_folders',
    'task_comments',
    'time_entries',
    'task_links',
    'task_templates',
  ];

  /// 1.7 tables (all synced both ways).
  static const v17Tables = [
    'project_folders',
    'task_comments',
    'time_entries',
    'task_links',
    'task_templates',
  ];
  static const localOnlyColumns = {'dirty', 'local_path'};

  static const schemaVersion = 5;

  static Future<AppDb> open() async {
    String path;
    if (kIsWeb) {
      // SQLite (WASM) in the browser: web/sqlite3.wasm + web/sqflite_sw.js
      databaseFactory = databaseFactoryFfiWeb;
      path = 'taskman.db';
    } else {
      final dir = await getApplicationSupportDirectory();
      await dir.create(recursive: true);
      path = p.join(dir.path, 'taskman.db');
    }
    return openWith(databaseFactory, path);
  }

  /// Opens (and creates/migrates) the database at [path] with [factory]; tests pass an in-memory FFI factory.
  static Future<AppDb> openWith(DatabaseFactory factory, String path) async {
    final db = await factory.openDatabase(
      path,
      options: OpenDatabaseOptions(
        version: schemaVersion,
        onUpgrade: (db, from, to) async {
          if (from < 5) {
            // v5 (server schema 14, app 1.7): task manager columns + new synced tables; re-pull to fill them.
            await _migrate5(db);
            _resetCursor = true;
          }
          if (from < 4) {
            _resetCursor = true;
            await db.execute(
              "ALTER TABLE projects ADD COLUMN file_view TEXT NOT NULL DEFAULT 'auto'",
            );
          }
          if (from < 2) {
            // v2: project codes/profile and document register fields. Re-pull everything so the new columns fill in.
            for (final c in ['code', 'client_code', 'client_name', 'profile']) {
              await db.execute('ALTER TABLE projects ADD COLUMN $c TEXT');
            }
            for (final c in [
              'category',
              'doc_code',
              'client_doc_code',
              'doc_title',
              'revision',
              'doc_status',
            ]) {
              await db.execute('ALTER TABLE files ADD COLUMN $c TEXT');
            }
            _resetCursor = true;
          }
          if (from < 3) {
            // v3: AI review state, document re-check flag, offline upload queue (voice notes / files made offline).
            for (final c in [
              'review_state',
              'review_by',
              'review_note',
              'ai_kind',
              'done_by',
            ]) {
              await db.execute('ALTER TABLE tasks ADD COLUMN $c TEXT');
            }
            await db.execute(
              'ALTER TABLE files ADD COLUMN needs_review INTEGER NOT NULL DEFAULT 0',
            );
            await db.execute(
              'ALTER TABLE files ADD COLUMN needs_review_reason TEXT',
            );
            await db.execute(_uploadQueue);
            _resetCursor = true;
          }
        },
        onCreate: (db, v) async {
          final b = db.batch();
          b.execute(
            '''CREATE TABLE projects (
        id TEXT PRIMARY KEY, name TEXT NOT NULL, description TEXT, type TEXT NOT NULL DEFAULT 'general', color INTEGER,
        file_view TEXT NOT NULL DEFAULT 'auto', status TEXT NOT NULL DEFAULT 'active', brief TEXT, brief_updated_at INTEGER, brief_author TEXT,
        code TEXT, client_code TEXT, client_name TEXT, profile TEXT,
        created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
        deleted INTEGER NOT NULL DEFAULT 0, dirty INTEGER NOT NULL DEFAULT 1)''',
          );
          b.execute(
            '''CREATE TABLE tasks (
        id TEXT PRIMARY KEY, project_id TEXT, parent_id TEXT, title TEXT NOT NULL, description TEXT,
        status TEXT NOT NULL DEFAULT 'todo', priority INTEGER NOT NULL DEFAULT 1, due_at INTEGER,
        source TEXT NOT NULL DEFAULT 'manual', source_ref TEXT, sort_order INTEGER NOT NULL DEFAULT 0,
        assignee_type TEXT, assignee_name TEXT, claimed_until INTEGER, result TEXT, created_by TEXT,
        desc_changed_at INTEGER, processed_at INTEGER, completed_at INTEGER, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
        review_state TEXT, review_by TEXT, review_note TEXT, ai_kind TEXT, done_by TEXT,
        deleted INTEGER NOT NULL DEFAULT 0, dirty INTEGER NOT NULL DEFAULT 1)''',
          );
          b.execute('CREATE INDEX tasks_project ON tasks(project_id)');
          b.execute('CREATE INDEX tasks_parent ON tasks(parent_id)');
          b.execute(
            '''CREATE TABLE contacts (
        id TEXT PRIMARY KEY, project_id TEXT NOT NULL, name TEXT NOT NULL, phone TEXT NOT NULL, role TEXT,
        created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
        deleted INTEGER NOT NULL DEFAULT 0, dirty INTEGER NOT NULL DEFAULT 1)''',
          );
          b.execute(
            '''CREATE TABLE history (
        id TEXT PRIMARY KEY, project_id TEXT, task_id TEXT, action TEXT NOT NULL, details TEXT,
        actor_type TEXT, actor_name TEXT, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
        deleted INTEGER NOT NULL DEFAULT 0, dirty INTEGER NOT NULL DEFAULT 1)''',
          );
          b.execute('CREATE INDEX history_task ON history(task_id)');
          b.execute('CREATE INDEX history_project ON history(project_id)');
          b.execute(
            '''CREATE TABLE attachments (
        id TEXT PRIMARY KEY, task_id TEXT, kind TEXT NOT NULL DEFAULT 'file', file_name TEXT, mime TEXT,
        size INTEGER, phone TEXT, stored_path TEXT,
        local_path TEXT, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
        deleted INTEGER NOT NULL DEFAULT 0, dirty INTEGER NOT NULL DEFAULT 1)''',
          );
          b.execute('CREATE INDEX attachments_task ON attachments(task_id)');
          b.execute(
            '''CREATE TABLE memories (
        id TEXT PRIMARY KEY, project_id TEXT, kind TEXT NOT NULL DEFAULT 'note', content TEXT NOT NULL, tags TEXT,
        source TEXT NOT NULL DEFAULT 'user', author TEXT, pinned INTEGER NOT NULL DEFAULT 0,
        created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
        deleted INTEGER NOT NULL DEFAULT 0, dirty INTEGER NOT NULL DEFAULT 1)''',
          );
          b.execute(
            '''CREATE TABLE files (
        id TEXT PRIMARY KEY, project_id TEXT NOT NULL, path TEXT NOT NULL, version_no INTEGER NOT NULL DEFAULT 0,
        size INTEGER NOT NULL DEFAULT 0, mime TEXT, sha256 TEXT, locked_by TEXT, locked_until INTEGER,
        category TEXT, doc_code TEXT, client_doc_code TEXT, doc_title TEXT, revision TEXT, doc_status TEXT,
        needs_review INTEGER NOT NULL DEFAULT 0, needs_review_reason TEXT,
        created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
        deleted INTEGER NOT NULL DEFAULT 0, dirty INTEGER NOT NULL DEFAULT 0)''',
          );
          // Calls seen on the phone that still need notes from the user (Android only, never synced).
          b.execute(
            '''CREATE TABLE call_queue (
        call_id TEXT PRIMARY KEY, phone TEXT, name TEXT, direction TEXT, started_at INTEGER NOT NULL,
        duration INTEGER NOT NULL DEFAULT 0, task_id TEXT, status TEXT NOT NULL DEFAULT 'pending')''',
          );
          b.execute(_uploadQueue);
          await b.commit(noResult: true);
          await _migrate5(db);
        },
      ),
    );
    await db.execute(
      'CREATE TABLE IF NOT EXISTS sync_bases (table_name TEXT NOT NULL,row_id TEXT NOT NULL,rev INTEGER NOT NULL,PRIMARY KEY(table_name,row_id))',
    );
    await db.execute(
      'CREATE TABLE IF NOT EXISTS sync_conflicts (table_name TEXT NOT NULL,row_id TEXT NOT NULL,reason TEXT,PRIMARY KEY(table_name,row_id))',
    );
    // The server's copy of a rejected row (fetched after the conflict) for the merge page.
    await _addColumns(db, 'sync_conflicts', {'server_row': 'TEXT'});
    return AppDb._(db);
  }

  /// Columns added to tasks in v5 (server schema 14). JSON lists/objects are stored as TEXT, like the server.
  static const _taskColumns5 = {
    'kind': "TEXT NOT NULL DEFAULT 'inbox'",
    'visibility': "TEXT NOT NULL DEFAULT 'private'",
    'assignee_ids': 'TEXT',
    'assign_mode': "TEXT NOT NULL DEFAULT 'first'",
    'done_ids': 'TEXT',
    'watcher_ids': 'TEXT',
    'created_by_id': 'INTEGER',
    'assigned_by_id': 'INTEGER',
    'start_at': 'INTEGER',
    'estimate_min': 'INTEGER',
    'starred': 'INTEGER NOT NULL DEFAULT 0',
    'blocked_reason': 'TEXT',
    'recurrence': 'TEXT',
    'recur_from_id': 'TEXT',
    'remind_offsets': 'TEXT',
    'remind_at': 'INTEGER',
    'checklist': 'TEXT',
    'tags': 'TEXT',
    'time_spent_sec': 'INTEGER NOT NULL DEFAULT 0',
    'template_id': 'TEXT',
    'gcal_event_id': 'TEXT',
    'delay_risk': 'INTEGER',
  };

  static const _syncTail =
      'created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, deleted INTEGER NOT NULL DEFAULT 0, dirty INTEGER NOT NULL DEFAULT 1';

  static Future<void> _addColumns(
    DatabaseExecutor db,
    String table,
    Map<String, String> cols,
  ) async {
    final have = (await db.rawQuery('PRAGMA table_info($table)'))
        .map((r) => r['name'])
        .toSet();
    for (final e in cols.entries) {
      if (!have.contains(e.key)) {
        await db.execute('ALTER TABLE $table ADD COLUMN ${e.key} ${e.value}');
      }
    }
  }

  /// Idempotent: used by onCreate (fresh install) and by the upgrade from v4.
  static Future<void> _migrate5(DatabaseExecutor db) async {
    await _addColumns(db, 'tasks', _taskColumns5);
    await db.execute(
      "UPDATE tasks SET kind = 'project' WHERE project_id IS NOT NULL AND kind <> 'project'",
    );
    await _addColumns(db, 'projects', {
      'folder_id': 'TEXT',
      'sort_order': 'INTEGER NOT NULL DEFAULT 0',
      'pinned': 'INTEGER NOT NULL DEFAULT 0',
    });
    // Resumable chunked uploads: the upload id and the next chunk survive an app kill; mime/comment for photos.
    await _addColumns(db, 'upload_queue', {
      'upload_id': 'TEXT',
      'next_chunk': 'INTEGER NOT NULL DEFAULT 0',
      'mime': 'TEXT',
      'comment_id': 'TEXT',
      'next_try_at': 'INTEGER NOT NULL DEFAULT 0',
    });
    await db.execute(
      'CREATE TABLE IF NOT EXISTS project_folders (id TEXT PRIMARY KEY, parent_id TEXT, name TEXT NOT NULL, color INTEGER, sort_order INTEGER NOT NULL DEFAULT 0, $_syncTail)',
    );
    await db.execute(
      "CREATE TABLE IF NOT EXISTS task_comments (id TEXT PRIMARY KEY, task_id TEXT NOT NULL, project_id TEXT, body TEXT, kind TEXT NOT NULL DEFAULT 'text', attachment_id TEXT, author_id INTEGER, author_name TEXT, $_syncTail)",
    );
    await db.execute(
      'CREATE INDEX IF NOT EXISTS task_comments_task ON task_comments(task_id)',
    );
    await db.execute(
      'CREATE TABLE IF NOT EXISTS time_entries (id TEXT PRIMARY KEY, task_id TEXT NOT NULL, project_id TEXT, person_id INTEGER, started_at INTEGER NOT NULL, ended_at INTEGER, seconds INTEGER NOT NULL DEFAULT 0, note TEXT, $_syncTail)',
    );
    await db.execute(
      'CREATE INDEX IF NOT EXISTS time_entries_task ON time_entries(task_id)',
    );
    await db.execute(
      'CREATE TABLE IF NOT EXISTS task_links (id TEXT PRIMARY KEY, task_id TEXT NOT NULL, depends_on_id TEXT NOT NULL, project_id TEXT, lag_days INTEGER NOT NULL DEFAULT 0, $_syncTail)',
    );
    await db.execute(
      'CREATE INDEX IF NOT EXISTS task_links_task ON task_links(task_id)',
    );
    await db.execute(
      'CREATE TABLE IF NOT EXISTS task_templates (id TEXT PRIMARY KEY, project_id TEXT, name TEXT NOT NULL, body TEXT NOT NULL, $_syncTail)',
    );
    // Small local key/value cache (people list, my person id, widget/notification bookkeeping). Never synced.
    await db.execute(
      'CREATE TABLE IF NOT EXISTS kv (k TEXT PRIMARY KEY, v TEXT)',
    );
  }

  Future<String?> kvGet(String k) async {
    final r = await db.query('kv', where: 'k = ?', whereArgs: [k]);
    return r.isEmpty ? null : r.first['v'] as String?;
  }

  Future<void> kvSet(String k, String? v) async {
    if (v == null) {
      await db.delete('kv', where: 'k = ?', whereArgs: [k]);
    } else {
      await db.insert('kv', {
        'k': k,
        'v': v,
      }, conflictAlgorithm: ConflictAlgorithm.replace);
    }
  }

  /// Files (voice notes, attachments) recorded while offline: uploaded by the sync after the task reaches the server.
  static const _uploadQueue = '''CREATE TABLE IF NOT EXISTS upload_queue (
        id TEXT PRIMARY KEY, task_id TEXT NOT NULL, kind TEXT NOT NULL DEFAULT 'voice', file_name TEXT NOT NULL,
        local_path TEXT, data BLOB, size INTEGER NOT NULL DEFAULT 0, duration_ms INTEGER, created_at INTEGER NOT NULL,
        tries INTEGER NOT NULL DEFAULT 0, last_error TEXT)''';

  /// Remove every local row (logout / session expired / different user).
  Future<void> wipe() async {
    final b = db.batch();
    for (final t in [
      ...pushTables,
      'files',
      'call_queue',
      'upload_queue',
      'sync_bases',
      'sync_conflicts',
      'kv',
    ]) {
      b.delete(t);
    }
    await b.commit(noResult: true);
  }

  /// Drop revoked data while preserving drafts in projects the person still has.
  Future<void> reconcileAccess(Map<String, dynamic> identity) async {
    final ids = (identity['project_ids'] as List?)?.cast<String>();
    final modules = ((identity['permissions']?['modules'] ?? []) as List)
        .cast<String>();
    const moduleMap = {
      'projects': 'projects',
      'tasks': 'tasks',
      'files': 'documents',
      'attachments': 'documents',
      'contacts': 'contacts',
      'memories': 'memories',
      'history': 'reports',
      'project_folders': 'projects',
      'task_comments': 'tasks',
      'time_entries': 'tasks',
      'task_links': 'tasks',
      'task_templates': 'tasks',
    };
    for (final table in [...pushTables, 'files']) {
      if (!modules.contains(moduleMap[table]) &&
          !(table == 'projects' &&
              [
                'tasks',
                'documents',
                'contracts',
                'finance',
                'memories',
                'contacts',
                'reports',
                'portal',
              ].any(modules.contains))) {
        await db.delete(table);
        continue;
      }
      if (ids != null) {
        // Folders are personal.
        if (table == 'project_folders') continue;
        // 1.7: tasks without a project (general/inbox) are visible per row; the server filters them on pull.
        final keepGeneral = const {
          'tasks',
          'task_comments',
          'time_entries',
          'task_links',
          'task_templates',
        }.contains(table);
        if (ids.isEmpty) {
          await db.delete(
            table,
            where: keepGeneral ? 'project_id IS NOT NULL' : null,
          );
          continue;
        }
        final placeholders = List.filled(ids.length, '?').join(',');
        final field = table == 'projects' ? 'id' : 'project_id';
        if (keepGeneral) {
          await db.delete(
            table,
            where: '$field IS NOT NULL AND $field NOT IN ($placeholders)',
            whereArgs: ids,
          );
        } else if (table == 'attachments') {
          await db.delete(
            table,
            where:
                'task_id NOT IN (SELECT id FROM tasks WHERE project_id IN ($placeholders) OR project_id IS NULL) OR task_id IS NULL',
            whereArgs: ids,
          );
        } else {
          await db.delete(
            table,
            where: '$field NOT IN ($placeholders) OR $field IS NULL',
            whereArgs: ids,
          );
        }
      }
    }
    for (final table in [...pushTables, 'files']) {
      for (final meta in ['sync_bases', 'sync_conflicts']) {
        await db.delete(
          meta,
          where: 'table_name=? AND row_id NOT IN (SELECT id FROM $table)',
          whereArgs: [table],
        );
      }
    }
    await db.delete(
      'upload_queue',
      where: 'task_id NOT IN (SELECT id FROM tasks)',
    );
  }

  Future<void> upsert(
    String table,
    Map<String, Object?> row, {
    bool dirty = true,
  }) async {
    await db.insert(table, {
      ...row,
      'dirty': dirty ? 1 : 0,
    }, conflictAlgorithm: ConflictAlgorithm.replace);
  }

  /// Applies a row pulled from the server unless the local copy has unsent, newer edits.
  Future<void> applyRemote(
    String table,
    Map<String, Object?> row, {
    DatabaseExecutor? executor,
  }) async {
    final handle = executor ?? db;
    final cur = await handle.query(
      table,
      columns: ['updated_at', 'dirty'],
      where: 'id = ?',
      whereArgs: [row['id']],
    );

    if (cur.isNotEmpty) {
      final localDirty = cur.first['dirty'] == 1;

      if (localDirty) return;
    }
    await handle.insert('sync_bases', {
      'table_name': table,
      'row_id': row['id'],
      'rev': row['rev'] ?? 0,
    }, conflictAlgorithm: ConflictAlgorithm.replace);
    final cols = await _columns(table, handle);
    final clean = <String, Object?>{};
    for (final e in row.entries) {
      if (cols.contains(e.key) && e.key != 'dirty') {
        clean[e.key] = localValue(e.value);
      }
    }
    if (cur.isEmpty) {
      await handle.insert(table, {...clean, 'dirty': 0});
    } else {
      await handle.update(
        table,
        {...clean, 'dirty': 0},
        where: 'id = ?',
        whereArgs: [row['id']],
      );
    }
  }

  Future<void> applyRemotePage(Map<String, dynamic> changes) async {
    await db.transaction((txn) async {
      for (final e in changes.entries) {
        final rows = (e.value as List).cast<Map>();
        if (rows.isEmpty) continue;
        final columns = await _columns(e.key, txn);
        if (columns.isEmpty) continue; // a table this app version does not know
        final ids = rows.map((r) => r['id']).toList();
        final current = await txn.query(
          e.key,
          columns: ['id', 'dirty'],
          where: 'id IN (${List.filled(ids.length, '?').join(',')})',
          whereArgs: ids,
        );
        final existing = {for (final r in current) r['id']: r['dirty']};
        final batch = txn.batch();
        for (final row in rows) {
          if (existing[row['id']] == 1) continue;
          final clean = <String, Object?>{
            for (final field in row.entries)
              if (columns.contains(field.key) && field.key != 'dirty')
                field.key as String: localValue(field.value),
          };
          if (e.key == 'tasks' &&
              !clean.containsKey('kind') &&
              !existing.containsKey(row['id'])) {
            // Older server: derive the kind from the project.
            clean['kind'] = clean['project_id'] == null ? 'inbox' : 'project';
          }
          batch.insert('sync_bases', {
            'table_name': e.key,
            'row_id': row['id'],
            'rev': row['rev'] ?? 0,
          }, conflictAlgorithm: ConflictAlgorithm.replace);
          if (existing.containsKey(row['id'])) {
            batch.update(
              e.key,
              {...clean, 'dirty': 0},
              where: 'id=?',
              whereArgs: [row['id']],
            );
          } else {
            batch.insert(e.key, {...clean, 'dirty': 0});
          }
        }
        await batch.commit(noResult: true);
      }
    });
  }

  /// SQLite cannot store lists/maps/bools: JSON columns arrive as text from the server, but accept decoded ones too.
  static Object? localValue(Object? v) {
    if (v is bool) return v ? 1 : 0;
    if (v is List || v is Map) return jsonEncode(v);
    return v;
  }

  final Map<String, Set<String>> _colCache = {};
  Future<Set<String>> _columns(
    String table, [
    DatabaseExecutor? executor,
  ]) async {
    final c = _colCache[table];
    if (c != null) return c;
    if (!RegExp(r'^[a-z_][a-z0-9_]*$').hasMatch(table)) return const {};
    final info = await (executor ?? db).rawQuery('PRAGMA table_info($table)');
    final cols = info.map((r) => r['name'] as String).toSet();
    if (cols.isNotEmpty) _colCache[table] = cols;
    return cols;
  }

  Future<List<Map<String, Object?>>> dirtyRows(String table) async {
    final rows = await db.query(table, where: 'dirty = 1', limit: 500);
    final out = <Map<String, Object?>>[];
    for (final row in rows) {
      final conflict = await db.query(
        'sync_conflicts',
        where: 'table_name=? AND row_id=?',
        whereArgs: [table, row['id']],
      );
      if (conflict.isNotEmpty) continue;
      final base = await db.query(
        'sync_bases',
        where: 'table_name=? AND row_id=?',
        whereArgs: [table, row['id']],
      );
      out.add({
        ...Map<String, Object?>.fromEntries(
          row.entries.where((e) => !localOnlyColumns.contains(e.key)),
        ),
        if (base.isNotEmpty) 'base_rev': base.first['rev'],
      });
    }
    return out;
  }

  Future<void> markClean(
    String table,
    List<String> ids,
    Map<String, int> updatedAtById,
  ) async {
    final b = db.batch();
    for (final id in ids) {
      // Only clear the flag if the row wasn't edited again while the push was in flight.
      b.update(
        table,
        {'dirty': 0},
        where: 'id = ? AND updated_at = ?',
        whereArgs: [id, updatedAtById[id]],
      );
    }
    await b.commit(noResult: true);
  }
}
