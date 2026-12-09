import 'dart:convert';
import 'dart:io';

import 'package:call_log/call_log.dart';
import 'package:flutter/foundation.dart' show kIsWeb, defaultTargetPlatform, TargetPlatform;
import 'package:flutter_sms_inbox/flutter_sms_inbox.dart';
import 'package:path/path.dart' as p;
import 'package:permission_handler/permission_handler.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:sqflite/sqflite.dart' show ConflictAlgorithm;

import 'api.dart';
import 'models.dart';
import 'phone.dart';
import 'settings.dart';
import 'store.dart';
import 'sync.dart';
import 'l10n.dart';

/// Android-only: turns calls, SMS and call recordings into tasks, and collects call notes.
class Capture {
  Capture._(this.state, this.settings, this.api, this.sync);
  final AppState state;
  final Settings settings;
  final Api api;
  final SyncService sync;

  static Capture? instance;
  static bool get supported => !kIsWeb && defaultTargetPlatform == TargetPlatform.android;

  static void init(AppState state, Settings settings, Api api, SyncService sync) {
    if (!supported) return;
    instance = Capture._(state, settings, api, sync);
    // First run: do not import the whole phone history.
    final now = nowMs();
    if (settings.lastCallTs == 0) settings.lastCallTs = now;
    if (settings.lastSmsTs == 0) settings.lastSmsTs = now;
    if (settings.lastRecordingTs == 0) settings.lastRecordingTs = now;
  }

  // ---------------- permissions ----------------
  static Future<bool> requestCallPermissions() async {
    final r = await [Permission.phone, Permission.contacts].request();
    return r[Permission.phone]?.isGranted ?? false;
  }

  static Future<bool> requestSmsPermission() async => (await Permission.sms.request()).isGranted;

  static Future<bool> requestNotificationPermission() async => (await Permission.notification.request()).isGranted;

  static Future<bool> requestStoragePermission() async {
    if ((await Permission.audio.request()).isGranted) return true;
    return (await Permission.storage.request()).isGranted;
  }

  /// The native receiver reads these flags from FlutterSharedPreferences; nothing else to start.
  Future<void> enableCallWatcher(bool prompt) async {
    if (prompt) await requestNotificationPermission();
  }

  // ---------------- scan ----------------
  bool _scanning = false;

  /// Returns the number of new items recorded.
  Future<int> scan() async {
    if (_scanning) return 0;
    _scanning = true;
    var n = 0;
    try {
      if (settings.callsEnabled) n += await _scanCalls();
      await _applyNotificationNotes();
      if (settings.smsEnabled) n += await _scanSms();
      if (settings.recordingsEnabled) n += await _scanRecordings();
    } finally {
      _scanning = false;
    }
    return n;
  }

  static final _callTitles = {
    CallType.incoming: 'تماس ورودی'.tr,
    CallType.outgoing: 'تماس خروجی'.tr,
    CallType.missed: 'تماس بی‌پاسخ'.tr,
    CallType.rejected: 'تماس ردشده'.tr,
  };

  Future<int> _scanCalls() async {
    if (!await Permission.phone.isGranted) return 0;
    final since = settings.lastCallTs;
    final entries = (await CallLog.query(dateFrom: since + 1)).toList()
      ..sort((a, b) => (a.timestamp ?? 0).compareTo(b.timestamp ?? 0));
    var n = 0;
    var maxTs = since;
    for (final e in entries) {
      final ts = e.timestamp ?? 0;
      if (ts <= since) continue;
      maxTs = ts > maxTs ? ts : maxTs;
      final kind = _callTitles[e.callType];
      if (kind == null || e.number == null) continue;
      final contact = state.contactForPhone(e.number);
      if (contact == null && !settings.unknownToInbox) continue;
      await _queueCall(e);
      n++;
    }
    settings.lastCallTs = maxTs;
    return n;
  }

  static String _callId(CallLogEntry e) => '${e.number}_${e.timestamp ?? 0}';

  /// Creates the call's task and its call_queue row (once per call). Returns the queue row.
  Future<Map<String, Object?>> _queueCall(CallLogEntry e) async {
    final id = _callId(e);
    final existing = await state.db.db.query('call_queue', where: 'call_id = ?', whereArgs: [id]);
    if (existing.isNotEmpty) return existing.first;
    final ts = e.timestamp ?? nowMs();
    final contact = state.contactForPhone(e.number);
    final who = contact?.name ?? e.name ?? e.number ?? '';
    final kind = _callTitles[e.callType] ?? 'تماس'.tr;
    final mins = (e.duration ?? 0) ~/ 60, secs = (e.duration ?? 0) % 60;
    final task = await state.addTask(
      title: '$kind — $who',
      projectId: contact?.projectId,
      source: 'call',
      sourceRef: e.number,
      createdAt: ts,
      description: null,
    );
    if ((e.duration ?? 0) > 0) {
      await state.log(task.projectId, task.id, 'call', 'مدت: {0}:{1}'.trArgs([mins, secs.toString().padLeft(2, '0')]));
    }
    final row = <String, Object?>{
      'call_id': id,
      'phone': e.number,
      'name': who,
      'direction': e.callType?.name,
      'started_at': ts,
      'duration': e.duration ?? 0,
      'task_id': task.id,
      // Missed calls don't need notes.
      'status': e.callType == CallType.missed || e.callType == CallType.rejected ? 'skipped' : 'pending',
    };
    await state.db.db.insert('call_queue', row, conflictAlgorithm: ConflictAlgorithm.ignore);
    return row;
  }

  /// The phone's call log (all numbers, last [days] days), newest first, merged with the notes status.
  /// status: 'none' (not recorded yet), 'pending', 'done' (has notes) or 'skipped'.
  Future<List<Map<String, Object?>>> callHistory({int days = 30}) async {
    if (!await Permission.phone.isGranted) return [];
    final from = nowMs() - days * 86400000;
    final entries = (await CallLog.query(dateFrom: from)).where((e) => e.number != null && e.timestamp != null).toList()
      ..sort((a, b) => b.timestamp!.compareTo(a.timestamp!));
    final rows = await state.db.db.query('call_queue', where: 'started_at >= ?', whereArgs: [from]);
    final queue = {for (final r in rows) r['call_id'] as String: r};
    return [
      for (final e in entries.take(500))
        () {
          final q = queue[_callId(e)];
          final contact = state.contactForPhone(e.number);
          return <String, Object?>{
            'call_id': _callId(e),
            'phone': e.number,
            'name': contact?.name ?? q?['name'] ?? ((e.name ?? '').isEmpty ? e.number : e.name),
            'direction': e.callType?.name,
            'started_at': e.timestamp,
            'duration': e.duration ?? 0,
            'task_id': q?['task_id'],
            'status': q?['status'] ?? 'none',
          };
        }(),
    ];
  }

  /// Makes sure a call from [callHistory] has a task and a queue row, so notes can be saved on it.
  Future<Map<String, Object?>> ensureCallRecorded(Map<String, Object?> call) async {
    if (call['task_id'] != null) return call;
    final ts = call['started_at'] as int;
    final entries = await CallLog.query(dateFrom: ts, dateTo: ts);
    final e = entries.where((x) => _callId(x) == call['call_id']).firstOrNull ??
        CallLogEntry(
          number: call['phone'] as String?,
          name: call['name'] as String?,
          timestamp: ts,
          duration: call['duration'] as int?,
          callType: CallType.values.where((t) => t.name == call['direction']).firstOrNull,
        );
    final row = await _queueCall(e);
    return {...call, 'task_id': row['task_id'], 'status': row['status']};
  }

  /// The latest answered/placed call (for the "after call" notification), recorded so it can take notes.
  Future<Map<String, Object?>?> latestCall() async {
    final list = await callHistory(days: 1);
    final c = list.where((c) => c['direction'] != 'missed' && c['direction'] != 'rejected').firstOrNull;
    return c == null ? null : ensureCallRecorded(c);
  }

  /// Notes typed directly in the "after call" notification (stored by the native receiver).
  Future<void> _applyNotificationNotes() async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.reload();
    final raw = prefs.getString('pendingCallNotes');
    if (raw == null || raw.isEmpty) return;
    await prefs.remove('pendingCallNotes');
    for (final item in (jsonDecode(raw) as List).cast<Map<String, dynamic>>()) {
      final at = (item['at'] as num).toInt();
      final note = (item['note'] as String).trim();
      if (note.isEmpty) continue;
      final rows = await state.db.db.query('call_queue',
          where: 'started_at <= ? AND started_at > ?', whereArgs: [at, at - 6 * 3600 * 1000], orderBy: 'started_at DESC', limit: 1);
      if (rows.isNotEmpty) {
        await saveCallNote(rows.first['call_id'] as String, note);
        continue;
      }
      // The call was not recorded (e.g. unknown number with "unknown numbers" off): find it in the call log.
      CallLogEntry? e;
      if (await Permission.phone.isGranted) {
        final entries = (await CallLog.query(dateFrom: at - 6 * 3600 * 1000, dateTo: at))
            .where((x) => x.number != null && x.callType != CallType.missed && x.callType != CallType.rejected)
            .toList()
          ..sort((a, b) => (b.timestamp ?? 0).compareTo(a.timestamp ?? 0));
        e = entries.firstOrNull;
      }
      if (e == null) {
        await state.addTask(title: 'توضیحات تماس'.tr, description: note, source: 'call', createdAt: at);
      } else {
        final row = await _queueCall(e);
        await saveCallNote(row['call_id'] as String, note);
      }
    }
  }

  Future<List<Map<String, Object?>>> pendingCalls() =>
      state.db.db.query('call_queue', where: "status = 'pending'", orderBy: 'started_at DESC', limit: 200);

  Future<void> saveCallNote(String callId, String note, {String? projectId, bool setProject = false}) async {
    final rows = await state.db.db.query('call_queue', where: 'call_id = ?', whereArgs: [callId]);
    if (rows.isEmpty) return;
    final task = state.task(rows.first['task_id'] as String?);
    if (task != null) {
      if (setProject && projectId != task.projectId) await state.moveTask(task, projectId: projectId);
      if (note.trim().isNotEmpty) {
        final old = (task.description ?? '').trim();
        task.description = old.isEmpty ? note.trim() : '$old\n\n${note.trim()}';
        await state.saveTask(task, logDetails: 'توضیحات تماس'.tr, descriptionChanged: true);
        await state.log(task.projectId, task.id, 'call_note', note.trim());
      }
    }
    await state.db.db.update('call_queue', {'status': 'done'}, where: 'call_id = ?', whereArgs: [callId]);
  }

  Future<void> skipCall(String callId) =>
      state.db.db.update('call_queue', {'status': 'skipped'}, where: 'call_id = ?', whereArgs: [callId]);

  Future<int> _scanSms() async {
    if (!await Permission.sms.isGranted) return 0;
    final since = settings.lastSmsTs;
    final msgs = await SmsQuery().querySms(kinds: [SmsQueryKind.inbox, SmsQueryKind.sent], count: 300, sort: true);
    var n = 0;
    var maxTs = since;
    final fresh = msgs.where((m) => (m.date?.millisecondsSinceEpoch ?? 0) > since).toList()
      ..sort((a, b) => a.date!.compareTo(b.date!));
    for (final m in fresh) {
      final ts = m.date!.millisecondsSinceEpoch;
      maxTs = ts > maxTs ? ts : maxTs;
      final contact = state.contactForPhone(m.address);
      if (contact == null && !settings.unknownToInbox) continue;
      if (contact == null && !RegExp(r'^\+?\d{8,}$').hasMatch((m.address ?? '').replaceAll(' ', ''))) continue; // skip service senders
      final who = contact?.name ?? m.address ?? '';
      final sent = m.kind == SmsMessageKind.sent;
      final line = '${sent ? '← من'.tr : '→ $who'}: ${m.body ?? ''}';
      // One task per number per day; later messages are appended.
      final day = DateTime.fromMillisecondsSinceEpoch(ts);
      final dayStart = DateTime(day.year, day.month, day.day).millisecondsSinceEpoch;
      final existing = state.allTasks().where((t) =>
          t.source == 'sms' && samePhone(t.sourceRef, m.address) && t.createdAt >= dayStart && t.createdAt < dayStart + 86400000);
      if (existing.isNotEmpty) {
        final t = existing.first;
        t.description = '${t.description ?? ''}\n$line'.trim();
        await state.saveTask(t, logDetails: 'پیامک جدید'.tr, descriptionChanged: true);
      } else {
        await state.addTask(
          title: 'پیامک — {0}'.trArgs([who]),
          projectId: contact?.projectId,
          description: line,
          source: 'sms',
          sourceRef: m.address,
          createdAt: ts,
        );
      }
      n++;
    }
    settings.lastSmsTs = maxTs;
    return n;
  }

  static const _audioExt = {'.mp3', '.m4a', '.aac', '.amr', '.wav', '.ogg', '.opus', '.3gp', '.3gpp'};

  Future<int> _scanRecordings() async {
    if (!api.loggedIn) return 0;
    final dir = Directory(settings.recordingsDir);
    if (!await dir.exists()) return 0;
    final done = settings.processedRecordings;
    final files = <File>[];
    await for (final e in dir.list(recursive: true, followLinks: false)) {
      if (e is File && _audioExt.contains(p.extension(e.path).toLowerCase()) && !done.contains(e.path)) {
        if ((await e.lastModified()).millisecondsSinceEpoch > settings.lastRecordingTs - 3600000) files.add(e);
      }
    }
    var n = 0;
    for (final f in files) {
      final modified = (await f.lastModified()).millisecondsSinceEpoch;
      final name = p.basename(f.path);
      final phones = extractPhones(name);
      // Find the call: same number if the file name has one, else the closest call that ended before the file was written.
      final rows = await state.db.db.query('call_queue',
          where: 'started_at BETWEEN ? AND ?', whereArgs: [modified - 4 * 3600000, modified + 60000], orderBy: 'started_at DESC');
      Map<String, Object?>? call;
      for (final r in rows) {
        if (phones.isEmpty || phones.any((ph) => samePhone(ph, r['phone'] as String?))) {
          call = r;
          break;
        }
      }
      String? taskId = call?['task_id'] as String?;
      if (taskId == null) {
        final contact = phones.isEmpty ? null : state.contactForPhone(phones.first);
        if (contact == null && !settings.unknownToInbox) {
          done.add(f.path);
          continue;
        }
        taskId = (await state.addTask(
          title: 'ضبط مکالمه — {0}'.trArgs([contact?.name ?? (phones.isEmpty ? name : phones.first)]),
          projectId: contact?.projectId,
          source: 'call',
          sourceRef: phones.isEmpty ? null : phones.first,
          createdAt: modified,
        ))
            .id;
      }
      try {
        await sync.pushNow();
        await api.uploadAttachment(await f.readAsBytes(), name,
            id: newId(), taskId: taskId, phone: phones.isEmpty ? (call?['phone'] as String?) : phones.first, recordedAt: modified);
        done.add(f.path);
        n++;
      } on ApiException {
        break; // offline or server error: retry next scan
      }
    }
    settings.processedRecordings = done;
    settings.lastRecordingTs = nowMs();
    if (n > 0) await sync.sync();
    return n;
  }
}
