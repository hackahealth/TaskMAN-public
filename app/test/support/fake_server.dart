// In-memory stand-in for the TaskMAN server (sync protocol of server/src/Sync.php + chunked uploads of Upload.php),
// used by the offline scenario tests. It speaks HTTP through an injected http.Client, so the real Api/SyncService
// code runs unchanged.
import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:crypto/crypto.dart' as crypto;
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:path/path.dart' as p;
import 'package:sqflite_common_ffi/sqflite_ffi.dart';
import 'package:taskman/api.dart';
import 'package:taskman/db.dart';
import 'package:taskman/settings.dart';
import 'package:taskman/store.dart';
import 'package:taskman/sync.dart';

class FakeServer extends http.BaseClient {
  /// table → id → row (as stored on the server, incl. rev).
  final Map<String, Map<String, Map<String, dynamic>>> tables = {};
  int rev = 0;
  int clock = 1700000000000;

  /// Every request path, in order.
  final List<String> requests = [];

  /// No network at all: every request fails like a dropped connection.
  bool offline = false;

  /// Apply the next request to [path] on the server, then lose the reply (connection drops mid-request).
  final Set<String> dropReplyOnce = {};

  /// Fail (connection error) when chunk [index] of an upload arrives, [times] times.
  int? failChunkIndex;
  int failChunkTimes = 0;

  /// upload_id → index → bytes
  final Map<String, Map<int, Uint8List>> chunks = {};

  /// attachment id → assembled bytes
  final Map<String, Uint8List> files = {};
  int finishCalls = 0;

  List<Map<String, dynamic>> people = [
    {'id': 1, 'name': 'یعقوب', 'initials': 'ی'},
    {'id': 2, 'name': 'Sara Ahmadi', 'initials': 'SA'},
  ];

  /// Server columns the client may not write (server-managed).
  static const serverManaged = {'time_spent_sec', 'gcal_event_id', 'delay_risk', 'stored_path'};

  int _now() => clock += 1000;

  Map<String, dynamic> rowOf(String table, String id) => tables[table]![id]!;

  /// A change made on the server by someone else (bumps rev like Sync::serverUpdate).
  void serverEdit(String table, String id, Map<String, dynamic> fields) {
    final r = tables[table]![id]!;
    r.addAll(fields);
    r['rev'] = ++rev;
    r['updated_at'] = _now();
  }

  @override
  Future<http.StreamedResponse> send(http.BaseRequest request) async {
    final path = request.url.path;
    requests.add('${request.method} $path');
    if (offline) throw http.ClientException('offline', request.url);
    Object? reply;
    var status = 200;
    try {
      reply = await _handle(request);
    } on _Err catch (e) {
      status = e.status;
      reply = {'error': e.message};
    }
    if (dropReplyOnce.remove(path)) {
      throw http.ClientException('connection reset', request.url);
    }
    final bytes = utf8.encode(jsonEncode(reply));
    return http.StreamedResponse(Stream.value(bytes), status, headers: {'content-type': 'application/json'});
  }

  Future<Object?> _handle(http.BaseRequest req) async {
    final path = req.url.path;
    Map<String, dynamic> body() => req is http.Request && req.body.isNotEmpty
        ? (jsonDecode(req.body) as Map).cast<String, dynamic>()
        : <String, dynamic>{};
    if (path == '/api/me') {
      return {'name': 'yaghoob', 'user_id': 1, 'access_stamp': 's1', 'is_admin': true,
        'permissions': {'modules': ['projects', 'tasks', 'documents', 'contacts', 'memories', 'reports', 'search', 'ai', 'settings']}};
    }
    if (path == '/api/people') return {'people': people};
    if (path == '/api/sync' && req.method == 'POST') return _push(body());
    if (path == '/api/sync' && req.method == 'GET') {
      final since = int.parse(req.url.queryParameters['since'] ?? '0');
      final out = <String, List<Map<String, dynamic>>>{};
      var max = since;
      for (final e in tables.entries) {
        final rows = e.value.values.where((r) => (r['rev'] as int) > since).toList()
          ..sort((a, b) => (a['rev'] as int) - (b['rev'] as int));
        out[e.key] = [for (final r in rows) Map.of(r)];
        for (final r in rows) {
          if ((r['rev'] as int) > max) max = r['rev'] as int;
        }
      }
      return {'access_stamp': 's1', 'cursor': max, 'more': false, 'changes': out};
    }
    final m = RegExp(r'^/api/sync/row/([a-z_]+)/(.+)$').firstMatch(path);
    if (m != null) {
      final r = tables[m[1]]?[m[2]];
      if (r == null) throw _Err(404, 'row not found');
      return Map.of(r);
    }
    if (path == '/api/upload/chunk') {
      final mr = req as http.MultipartRequest;
      final index = int.parse(mr.fields['index']!);
      if (failChunkIndex == index && failChunkTimes > 0) {
        failChunkTimes--;
        throw http.ClientException('connection lost during chunk', req.url);
      }
      final data = await mr.files.first.finalize().fold<List<int>>([], (a, b) => a..addAll(b));
      chunks.putIfAbsent(mr.fields['upload_id']!, () => {})[index] = Uint8List.fromList(data);
      return {'ok': true, 'index': index, 'size': data.length};
    }
    if (path == '/api/upload/finish') {
      finishCalls++;
      final b = body();
      final parts = chunks[b['upload_id']] ?? {};
      final total = b['total'] as int;
      final missing = [for (var i = 0; i < total; i++) if (!parts.containsKey(i)) i];
      if (missing.isNotEmpty) throw _Err(409, 'missing chunks: ${missing.join(',')}');
      final all = <int>[for (var i = 0; i < total; i++) ...parts[i]!];
      if (b['size'] != null && b['size'] != all.length) throw _Err(422, 'size mismatch');
      if (b['sha256'] != null && b['sha256'] != crypto.sha256.convert(all).toString()) {
        throw _Err(422, 'checksum mismatch');
      }
      final taskId = b['task_id'] as String?;
      if (taskId != null && tables['tasks']?[taskId] == null) throw _Err(404, 'task not found');
      final id = b['attachment_id'] as String;
      files[id] = Uint8List.fromList(all);
      final name = b['name'] as String;
      final isAudio = RegExp(r'\.(m4a|webm|mp3|ogg|aac)$').hasMatch(name);
      tables.putIfAbsent('attachments', () => {})[id] = {
        'id': id, 'task_id': taskId, 'kind': isAudio ? (b['kind'] == 'voice' ? 'voice' : 'audio') : 'file',
        'file_name': name, 'mime': b['mime'] ?? '', 'size': all.length, 'stored_path': '1/$id',
        'created_at': b['recorded_at'] ?? _now(), 'updated_at': _now(), 'deleted': 0, 'rev': ++rev,
      };
      chunks.remove(b['upload_id']);
      return {'attachment_id': id, 'size': all.length};
    }
    if (path == '/api/projects/order') {
      for (final pr in (body()['projects'] as List? ?? [])) {
        final r = tables['projects']?[pr['id']];
        if (r != null) {
          serverEdit('projects', pr['id'], {'sort_order': pr['sort_order'], 'folder_id': pr['folder_id'], 'pinned': pr['pinned']});
        }
      }
      return {'ok': true};
    }
    throw _Err(404, 'not found: $path');
  }

  /// Sync::push: a row that exists needs base_rev == rev, otherwise it is rejected (conflict).
  Map<String, dynamic> _push(Map<String, dynamic> body) {
    final results = <String, List<Map<String, dynamic>>>{};
    for (final e in body.entries) {
      final t = tables.putIfAbsent(e.key, () => {});
      for (final raw in (e.value as List).cast<Map>()) {
        final row = raw.cast<String, dynamic>();
        final id = row['id'] as String;
        final cur = t[id];
        final ok = cur == null || (row['base_rev'] != null && row['base_rev'] == cur['rev']);
        if (ok) {
          final stored = <String, dynamic>{...?cur};
          for (final f in row.entries) {
            if (f.key == 'base_rev' || serverManaged.contains(f.key)) continue;
            stored[f.key] = f.value;
          }
          stored['rev'] = ++rev;
          stored['updated_at'] = _now();
          t[id] = stored;
        }
        results.putIfAbsent(e.key, () => []).add({'id': id, 'accepted': ok, 'reason': ok ? null : 'conflict_or_permission'});
      }
    }
    return {'results': results};
  }
}

class _Err implements Exception {
  _Err(this.status, this.message);
  final int status;
  final String message;
}

/// Settings kept in memory (one per simulated device; shared_preferences is a process-wide singleton).
class MemSettings extends Fake implements Settings {
  @override
  String serverUrl = 'https://taskman.test';
  @override
  String? token = 'tok';
  @override
  String? username = 'yaghoob';
  @override
  String? accessStamp;
  @override
  int syncCursor = 0;
  @override
  int? lastSyncAt;
}

/// One simulated device: its own SQLite file, store and sync service, talking to [server].
class Device {
  Device._(this.db, this.state, this.api, this.sync, this.settings);
  final AppDb db;
  final AppState state;
  final Api api;
  final SyncService sync;
  final MemSettings settings;

  static int _n = 0;

  static Future<Device> open(FakeServer server, {String? path}) async {
    sqfliteFfiInit();
    final dir = await Directory.systemTemp.createTemp('taskman_test_');
    final file = path ?? p.join(dir.path, 'device${_n++}.db');
    final db = await AppDb.openWith(databaseFactoryFfi, file);
    final settings = MemSettings();
    final state = AppState(db)..userName = 'yaghoob';
    await state.load();
    final api = Api(settings, client: server);
    final sync = SyncService(db, api, settings, state);
    state.onLocalChange = () {};
    state.peopleFetcher = sync.refreshPeople;
    return Device._(db, state, api, sync, settings);
  }

  Future<int> dirtyCount() async {
    var n = 0;
    for (final t in AppDb.pushTables) {
      n += (await db.db.query(t, where: 'dirty = 1')).length;
    }
    return n;
  }

  Future<void> close() async {
    sync.dispose();
    await db.db.close();
  }
}
