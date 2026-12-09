import 'dart:async';
import 'dart:convert';
import 'dart:math';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter/foundation.dart';
import 'package:sqflite/sqflite.dart' show ConflictAlgorithm;

import 'api.dart';
import 'db.dart';
import 'models.dart';
import 'settings.dart';
import 'store.dart';
import 'upload_queue.dart';
import 'l10n.dart';

/// What the sync indicator shows.
enum SyncPhase { idle, syncing, offline, error }

class SyncStatus {
  const SyncStatus({
    this.phase = SyncPhase.idle,
    this.pending = 0,
    this.pendingUploads = 0,
    this.conflicts = 0,
    this.error,
    this.lastSyncAt,
    this.nextRetryAt,
  });

  final SyncPhase phase;

  /// Local rows not on the server yet + files waiting to upload.
  final int pending;
  final int pendingUploads;
  final int conflicts;
  final String? error;
  final int? lastSyncAt;

  /// When the next automatic retry runs after a failure (exponential backoff).
  final int? nextRetryAt;

  SyncStatus copyWith({
    SyncPhase? phase,
    int? pending,
    int? pendingUploads,
    int? conflicts,
    String? error,
    bool clearError = false,
    int? lastSyncAt,
    int? nextRetryAt,
    bool clearRetry = false,
  }) => SyncStatus(
    phase: phase ?? this.phase,
    pending: pending ?? this.pending,
    pendingUploads: pendingUploads ?? this.pendingUploads,
    conflicts: conflicts ?? this.conflicts,
    error: clearError ? null : (error ?? this.error),
    lastSyncAt: lastSyncAt ?? this.lastSyncAt,
    nextRetryAt: clearRetry ? null : (nextRetryAt ?? this.nextRetryAt),
  );

  @override
  String toString() =>
      'SyncStatus($phase, pending: $pending, uploads: $pendingUploads, conflicts: $conflicts, error: $error)';
}

/// Push local changes, pull server changes. Runs after local edits (debounced), periodically, and on demand.
///
/// Weak internet: every local change is a dirty row in SQLite until the server confirms it, so nothing is lost when
/// the connection drops or the app is killed mid-sync. A failed sync retries with exponential backoff (5 s … 5 min),
/// and immediately when the network comes back. A push whose reply was lost is re-sent; the server then rejects it
/// (base_rev is stale) and the row is compared with the server copy: identical → accepted, different → conflict.
class SyncService extends ChangeNotifier {
  SyncService(this.db, this.api, this.settings, this.state);
  final AppDb db;
  final Api api;
  final Settings settings;
  final AppState state;

  bool running = false;
  String? lastError;
  String? accessStamp;
  int conflictCount = 0;
  Timer? _debounce;
  Timer? _periodic;
  Timer? _retry;
  StreamSubscription? _net;

  /// Files (voice notes, photos…) recorded offline and not uploaded yet.
  int pendingUploads = 0;

  /// Consecutive failed syncs (drives the backoff).
  int failures = 0;
  int? _nextRetryAt;
  int _peopleFetchedAt = 0;

  /// Current status for the sync indicator (also as [statusStream]).
  final ValueNotifier<SyncStatus> status = ValueNotifier(const SyncStatus());
  final StreamController<SyncStatus> _statusCtl =
      StreamController<SyncStatus>.broadcast();
  Stream<SyncStatus> get statusStream => _statusCtl.stream;

  void _setStatus(SyncStatus s) {
    status.value = s;
    if (!_statusCtl.isClosed) _statusCtl.add(s);
  }

  /// Backoff after [n] consecutive failures: 5 s, 10 s, 20 s … at most 5 minutes.
  static Duration retryDelay(int n) =>
      Duration(seconds: min(300, 5 * pow(2, max(0, n - 1)).toInt()));

  void start() {
    state.onLocalChange = schedule;
    state.peopleFetcher = refreshPeople;
    _periodic?.cancel();
    _periodic = Timer.periodic(const Duration(minutes: 1), (_) {
      if (_nextRetryAt == null || nowMs() >= _nextRetryAt!) sync();
    });
    // Back online → send what was made offline right away.
    _net?.cancel();
    try {
      _net = Connectivity().onConnectivityChanged.listen((r) {
        if (r.any((x) => x != ConnectivityResult.none)) {
          failures = 0;
          _nextRetryAt = null;
          schedule();
        } else {
          _setStatus(status.value.copyWith(phase: SyncPhase.offline));
        }
      });
    } catch (_) {}
    UploadQueue.changes.addListener(_countUploads);
    _countUploads();
    sync();
  }

  Future<void> _countUploads() async {
    final n = await UploadQueue.count(db);
    if (n != pendingUploads) {
      pendingUploads = n;
      notifyListeners();
    }
    await refreshPending();
  }

  /// Recounts what is waiting for the server.
  Future<void> refreshPending() async {
    var rows = 0;
    for (final t in AppDb.pushTables) {
      final r = await db.db.rawQuery(
        'SELECT COUNT(*) AS c FROM $t WHERE dirty = 1 AND id NOT IN (SELECT row_id FROM sync_conflicts WHERE table_name = ?)',
        [t],
      );
      rows += (r.first['c'] as num?)?.toInt() ?? 0;
    }
    final uploads = await UploadQueue.count(db);
    pendingUploads = uploads;
    _setStatus(
      status.value.copyWith(
        pending: rows + uploads,
        pendingUploads: uploads,
        conflicts: conflictCount,
      ),
    );
  }

  void schedule() {
    _debounce?.cancel();
    _debounce = Timer(const Duration(seconds: 2), sync);
    refreshPending();
  }

  void _scheduleRetry() {
    failures++;
    final d = retryDelay(failures);
    _nextRetryAt = nowMs() + d.inMilliseconds;
    _retry?.cancel();
    _retry = Timer(d, sync);
  }

  static bool _isNetwork(Object e) =>
      e is! ApiException || e.status == null || e.status! >= 500;

  Future<bool> sync() async {
    if (running || !api.loggedIn) return false;
    running = true;
    _retry?.cancel();
    _setStatus(status.value.copyWith(phase: SyncPhase.syncing));
    notifyListeners();
    try {
      final identity = await api.get('/api/me');
      final stamp = identity['access_stamp'] as String?;
      if (settings.accessStamp != null && settings.accessStamp != stamp) {
        await db.reconcileAccess(identity);
        settings.syncCursor = 0;
        await state.load();
      }
      accessStamp = stamp;
      settings.accessStamp = stamp;
      state.setIdentity(identity);
      await state.setMyPersonId((identity['user_id'] as num?)?.toInt());
      await _flushOutbox();
      await _push();
      var changed = await UploadQueue.flush(db, api) > 0;
      while (true) {
        final r = await api.get('/api/sync', {
          'since': '${settings.syncCursor}',
        });
        if (r['access_stamp'] != null &&
            r['access_stamp'] != settings.accessStamp) {
          final updated = await api.get('/api/me');
          await db.reconcileAccess(updated);
          state.setIdentity(updated);
          settings.accessStamp = updated['access_stamp'] as String?;
          settings.syncCursor = 0;
          await state.load();
          continue;
        }
        final changes = (r['changes'] as Map).cast<String, dynamic>();
        await db.applyRemotePage(changes);
        if (changes.values.any((rows) => (rows as List).isNotEmpty)) {
          changed = true;
        }
        settings.syncCursor = (r['cursor'] as num).toInt();
        if (r['more'] != true) break;
      }
      settings.lastSyncAt = nowMs();
      conflictCount = (await db.db.query('sync_conflicts')).length;
      lastError = conflictCount > 0
          ? '{0} تغییر نیازمند بررسی همگام‌سازی است'.trArgs([conflictCount])
          : null;
      if (changed) await state.load();
      if (nowMs() - _peopleFetchedAt > 10 * 60 * 1000) {
        await refreshPeople().catchError((_) {});
      }
      failures = 0;
      _nextRetryAt = null;
      _setStatus(
        status.value.copyWith(
          phase: conflictCount > 0 ? SyncPhase.error : SyncPhase.idle,
          error: lastError,
          clearError: lastError == null,
          lastSyncAt: settings.lastSyncAt,
          clearRetry: true,
        ),
      );
      return true;
    } on ApiException catch (e) {
      lastError = e.message;
      if (e.unauthorized) {
        running = false;
        await signOut(callServer: false);
        _setStatus(
          status.value.copyWith(phase: SyncPhase.error, error: e.message),
        );
        return false;
      }
      _scheduleRetry();
      _setStatus(
        status.value.copyWith(
          phase: _isNetwork(e) && e.status == null
              ? SyncPhase.offline
              : SyncPhase.error,
          error: e.message,
          nextRetryAt: _nextRetryAt,
        ),
      );
      return false;
    } catch (e, stack) {
      if (kDebugMode) debugPrint('Synchronization error: $e\n$stack');
      lastError =
          'همگام‌سازی کامل نشد؛ اتصال یا ذخیره‌سازی محلی را بررسی کنید.'.tr;
      _scheduleRetry();
      _setStatus(
        status.value.copyWith(
          phase: SyncPhase.offline,
          error: lastError,
          nextRetryAt: _nextRetryAt,
        ),
      );
      return false;
    } finally {
      running = false;
      await refreshPending().catchError((_) {});
      notifyListeners();
    }
  }

  /// Sends queued REST requests (e.g. project order) in order. A refused request (4xx) is dropped; a network error
  /// stops here and the rest stay queued.
  Future<void> _flushOutbox() async {
    final raw = await db.kvGet('outbox');
    if (raw == null) return;
    final list = (jsonDecode(raw) as List).cast<Map>();
    while (list.isNotEmpty) {
      final op = list.first;
      try {
        await api.post(op['path'] as String, op['body']);
      } on ApiException catch (e) {
        if (_isNetwork(e)) {
          await db.kvSet('outbox', jsonEncode(list));
          rethrow;
        }
        // Refused (old server without this route, no permission…): drop it.
      }
      list.removeAt(0);
      await db.kvSet('outbox', list.isEmpty ? null : jsonEncode(list));
    }
  }

  Future<void> _push() async {
    for (var round = 0; round < 20; round++) {
      final body = <String, List<Map<String, Object?>>>{};
      final stamps = <String, Map<String, int>>{};
      for (final t in AppDb.pushTables) {
        final rows = await db.dirtyRows(t);
        if (rows.isEmpty) continue;
        body[t] = rows;
        stamps[t] = {
          for (final r in rows)
            r['id'] as String: (r['updated_at'] as num).toInt(),
        };
      }
      if (body.isEmpty) return;
      final reply = await api.post('/api/sync', body);
      final results = (reply['results'] as Map?) ?? {};
      for (final e in results.entries) {
        final table = e.key as String;
        final accepted = <String>[];
        for (final row in (e.value as List)) {
          final id = row['id'] as String;
          if (row['accepted'] == true) {
            accepted.add(id);
          } else {
            final local = body[table]?.where((r) => r['id'] == id).firstOrNull;
            if (await _resolveRejected(table, id, local)) {
              continue;
            }
            await db.db.insert('sync_conflicts', {
              'table_name': table,
              'row_id': id,
              'reason': row['reason'] ?? 'conflict',
            }, conflictAlgorithm: ConflictAlgorithm.replace);
            await _keepServerCopy(table, id);
          }
        }
        await db.markClean(table, accepted, stamps[table] ?? {});
      }
      if (body.values.every((l) => l.length < 500)) return;
    }
  }

  /// Columns never compared when deciding if a rejected row already matches the server.
  static const _metaColumns = {
    'id',
    'user_id',
    'updated_at',
    'created_at',
    'rev',
    'base_rev',
    'dirty',
    'local_path',
    'desc_changed_at',
    'stored_path',
    'actor_type',
    'actor_name',
    'author',
    'created_by',
  };

  static String _norm(Object? v) {
    if (v == null) return '';
    if (v is bool) return v ? '1' : '0';
    if (v is List || v is Map) return jsonEncode(v);
    if (v is double && v == v.roundToDouble()) return v.toInt().toString();
    return v.toString();
  }

  /// True when [local] carries the same content as [server] (the push was applied before, its reply was lost).
  static bool sameContent(Map<String, Object?> local, Map server) {
    for (final e in local.entries) {
      if (_metaColumns.contains(e.key) || Task.serverManaged.contains(e.key)) {
        continue;
      }
      if (!server.containsKey(e.key)) continue;
      if (_norm(e.value) != _norm(server[e.key])) return false;
    }
    return true;
  }

  /// A row the server refused: refetch the server copy. Same content → it is already there (a retried push after a
  /// lost reply): mark it clean and adopt the server revision. Otherwise it stays a conflict for the merge page.
  Future<bool> _resolveRejected(
    String table,
    String id,
    Map<String, Object?>? local,
  ) async {
    if (local == null) return false;
    Map<String, dynamic> server;
    try {
      server = await api.get('/api/sync/row/$table/$id');
    } on ApiException catch (e) {
      if (_isNetwork(e)) rethrow;
      return false; // not on the server (permission refused) → real conflict
    }
    if (!sameContent(local, server)) return false;
    // Later local edits (if any) now build on the server revision.
    await db.db.insert('sync_bases', {
      'table_name': table,
      'row_id': id,
      'rev': (server['rev'] as num?)?.toInt() ?? 0,
    }, conflictAlgorithm: ConflictAlgorithm.replace);
    await db.db.delete(
      'sync_conflicts',
      where: 'table_name = ? AND row_id = ?',
      whereArgs: [table, id],
    );
    await db.db.update(
      table,
      {'dirty': 0},
      where: 'id = ? AND updated_at = ?',
      whereArgs: [id, local['updated_at']],
    );
    await db.applyRemote(table, server.cast<String, Object?>());
    return true;
  }

  /// Stores the server's copy of a conflicting row (for the merge page and so the base revision is known).
  Future<void> _keepServerCopy(String table, String id) async {
    try {
      final server = await api.get('/api/sync/row/$table/$id');
      await db.db.update(
        'sync_conflicts',
        {'server_row': jsonEncode(server)},
        where: 'table_name = ? AND row_id = ?',
        whereArgs: [table, id],
      );
    } catch (_) {}
  }

  /// Refreshes the cached people list (GET /api/people), optionally for one project. Old servers: ignored.
  Future<void> refreshPeople({String? projectId}) async {
    if (!api.loggedIn) return;
    try {
      final rows = await api.people(projectId: projectId);
      await state.cachePeople(rows, projectId: projectId);
      if (projectId == null) _peopleFetchedAt = nowMs();
    } on ApiException catch (e) {
      // Route not on this server: do not ask again for a while.
      if (e.status == 404) _peopleFetchedAt = nowMs();
    }
  }

  /// Log in and download everything fresh.
  Future<void> signIn(
    String serverUrl,
    String username,
    String password,
  ) async {
    await api.login(serverUrl, username, password);
    await db.wipe();
    settings.syncCursor = 0;
    state.userName = username;
    state.myPersonId = null;
    await state.load();
    await sync();
  }

  /// Log out and remove all local data from this device/browser.
  Future<void> signOut({bool callServer = true}) async {
    if (callServer) {
      await api.logout();
    } else {
      settings.token = null;
    }
    settings.syncCursor = 0;
    settings.lastSyncAt = null;
    await db.wipe();
    state.myPersonId = null;
    await state.load();
    notifyListeners();
  }

  /// Make sure a locally created row exists on the server before referencing it (e.g. uploads).
  Future<void> pushNow() async {
    if (!api.loggedIn) throw ApiException('ابتدا وارد حساب شوید'.tr);
    await _push();
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _periodic?.cancel();
    _retry?.cancel();
    _net?.cancel();
    _statusCtl.close();
    UploadQueue.changes.removeListener(_countUploads);
    super.dispose();
  }
}
