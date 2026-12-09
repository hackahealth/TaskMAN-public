import 'dart:math';

import 'package:crypto/crypto.dart' as crypto;
import 'package:flutter/foundation.dart';

import 'api.dart';
import 'db.dart';
import 'models.dart';
import 'store.dart' show newId;
import 'voice_file.dart';

/// A file waiting to be uploaded (recorded, photographed or attached while offline).
class QueuedUpload {
  QueuedUpload.fromMap(Map<String, Object?> m)
    : id = m['id'] as String,
      taskId = m['task_id'] as String,
      kind = (m['kind'] ?? 'voice') as String,
      fileName = m['file_name'] as String,
      localPath = m['local_path'] as String?,
      data = m['data'] as Uint8List?,
      size = (m['size'] as num?)?.toInt() ?? 0,
      durationMs = (m['duration_ms'] as num?)?.toInt(),
      createdAt = (m['created_at'] as num?)?.toInt() ?? 0,
      tries = (m['tries'] as num?)?.toInt() ?? 0,
      lastError = m['last_error'] as String?,
      uploadId = m['upload_id'] as String?,
      nextChunk = (m['next_chunk'] as num?)?.toInt() ?? 0,
      mime = m['mime'] as String?,
      commentId = m['comment_id'] as String?,
      nextTryAt = (m['next_try_at'] as num?)?.toInt() ?? 0;

  /// Also the attachment id on the server (so a re-sent file never makes a duplicate).
  final String id;
  final String taskId;

  /// voice | photo | file
  final String kind;
  final String fileName;
  final String? localPath;
  final Uint8List? data;
  final int size;
  final int? durationMs;
  final int createdAt;
  final int tries;
  final String? lastError;

  /// Chunked upload in progress: its id and the first chunk the server has not confirmed yet.
  final String? uploadId;
  final int nextChunk;
  final String? mime;
  final String? commentId;
  final int nextTryAt;
}

/// Offline-first uploads: a file is saved on the device at once and sent when the server is reachable.
/// Uploads are resumable: the chunked upload id and progress are stored, so a dropped connection or a killed app
/// continues with the next missing chunk instead of starting over.
class UploadQueue {
  static final changes = ValueNotifier<int>(0);

  /// Chunk size for /api/upload/chunk (tests make it small).
  static int chunkSize = 1024 * 1024;

  /// Reads a queued file from the device (overridable in tests).
  static Future<Uint8List> Function(String path) readFile = readVoice;

  /// Returns the queue id, which is also the attachment id the server will use.
  static Future<String> add(
    AppDb db, {
    required String taskId,
    required String fileName,
    String kind = 'voice',
    String? localPath,
    Uint8List? data,
    int size = 0,
    int? durationMs,
    String? mime,
    String? commentId,
    String? id,
  }) async {
    final qid = id ?? newId();
    await db.db.insert('upload_queue', {
      'id': qid,
      'task_id': taskId,
      'kind': kind,
      'file_name': fileName,
      'local_path': (localPath ?? '').isEmpty ? null : localPath,
      'data': data,
      'size': size == 0 ? (data?.length ?? 0) : size,
      'duration_ms': durationMs,
      'created_at': nowMs(),
      'mime': mime,
      'comment_id': commentId,
    });
    changes.value++;
    return qid;
  }

  static Future<List<QueuedUpload>> of(AppDb db, [String? taskId]) async =>
      (await db.db.query(
        'upload_queue',
        where: taskId == null ? null : 'task_id = ?',
        whereArgs: taskId == null ? null : [taskId],
        orderBy: 'created_at',
      )).map(QueuedUpload.fromMap).toList();

  static Future<int> count(AppDb db) async =>
      ((await db.db.rawQuery('SELECT COUNT(*) AS c FROM upload_queue'))
                  .first['c']
              as num?)
          ?.toInt() ??
      0;

  static Future<void> remove(AppDb db, QueuedUpload q) async {
    await db.db.delete('upload_queue', where: 'id = ?', whereArgs: [q.id]);
    await deleteVoice(q.localPath);
    changes.value++;
  }

  static String _newUploadId() {
    final rnd = Random.secure();
    return List.generate(
      16,
      (_) => rnd.nextInt(256).toRadixString(16).padLeft(2, '0'),
    ).join();
  }

  /// Delay before retrying a file the server refused with a temporary error.
  static int backoffMs(int tries) =>
      min(60 * 60 * 1000, 5000 * pow(2, min(tries, 12)).toInt());

  /// Uploads everything queued (the tasks were pushed just before). Returns how many were sent.
  /// Stops at the first network failure (offline); the progress of the current file is kept.
  static Future<int> flush(AppDb db, Api api, {int? now}) async {
    var sent = 0;
    final t = now ?? nowMs();
    for (final q in await of(db)) {
      if (q.nextTryAt > t) continue;
      try {
        await _send(db, api, q);
        await remove(db, q);
        sent++;
      } on ApiException catch (e) {
        // A connection failure wrapped by the api: offline.
        if (e.status == null) break;
        // 4xx other than auth: the server refuses this file (task deleted, no access…): keep it visible with the reason.
        await db.db.update(
          'upload_queue',
          {
            'tries': q.tries + 1,
            'last_error': e.message,
            'next_try_at': t + backoffMs(q.tries + 1),
          },
          where: 'id = ?',
          whereArgs: [q.id],
        );
        changes.value++;
        if (e.status! >= 500 || e.unauthorized) break;
      } catch (_) {
        break; // offline: try again on the next sync
      }
    }
    return sent;
  }

  static Future<void> _send(AppDb db, Api api, QueuedUpload q) async {
    final bytes = q.data ?? await readFile(q.localPath!);
    final chunk = chunkSize;
    final total = bytes.isEmpty ? 1 : (bytes.length + chunk - 1) ~/ chunk;
    var uploadId = q.uploadId;
    var next = q.nextChunk;
    if (uploadId == null || next > total) {
      uploadId = _newUploadId();
      next = 0;
      await db.db.update(
        'upload_queue',
        {'upload_id': uploadId, 'next_chunk': 0},
        where: 'id = ?',
        whereArgs: [q.id],
      );
    }
    Future<void> sendPart(int i) => api.uploadChunk(
      uploadId!,
      i,
      bytes.sublist(i * chunk, min((i + 1) * chunk, bytes.length)),
    );
    for (var i = next; i < total; i++) {
      await sendPart(i);
      await db.db.update(
        'upload_queue',
        {'next_chunk': i + 1},
        where: 'id = ?',
        whereArgs: [q.id],
      );
    }
    final finish = {
      'upload_id': uploadId,
      'total': total,
      'name': q.fileName,
      'size': bytes.length,
      'sha256': crypto.sha256.convert(bytes).toString(),
      'target': 'attachment',
      'attachment_id': q.id,
      'task_id': q.taskId,
      'kind': q.kind,
      'mime': ?q.mime,
      'recorded_at': q.createdAt,
    };
    try {
      await api.finishUpload(finish);
    } on ApiException catch (e) {
      if (e.status == 409) {
        // Server lost some parts (cleaned after a day, or never arrived): send the missing ones and finish again.
        final m = RegExp(r'missing chunks:\s*([\d,\s]+)').firstMatch(e.message);
        final missing = m == null
            ? List.generate(total, (i) => i)
            : m
                  .group(1)!
                  .split(',')
                  .map((x) => int.tryParse(x.trim()))
                  .whereType<int>()
                  .where((i) => i < total)
                  .toList();
        for (final i
            in missing.isEmpty ? List.generate(total, (i) => i) : missing) {
          await sendPart(i);
        }
        await api.finishUpload(finish);
      } else if (e.status == 422) {
        // Corrupted on the way: start this file again from the first chunk next time.
        await db.db.update(
          'upload_queue',
          {'upload_id': null, 'next_chunk': 0},
          where: 'id = ?',
          whereArgs: [q.id],
        );
        rethrow;
      } else {
        rethrow;
      }
    }
  }
}
