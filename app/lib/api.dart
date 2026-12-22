import 'dart:convert';
import 'dart:math';
import 'dart:typed_data';

import 'package:crypto/crypto.dart' as crypto;

import 'package:http/http.dart' as http;

import 'settings.dart';
import 'l10n.dart';

class ApiException implements Exception {
  ApiException(this.message, [this.status]);
  final String message;
  final int? status;
  bool get unauthorized => status == 401;
  @override
  String toString() => message;
}

/// Thin client for the TaskMAN server (REST + the same tools the AIs use over MCP).
class Api {
  // ignore: prefer_initializing_formals
  Api(this.settings, {http.Client? client}) : _client = client;
  final Settings settings;

  /// Injected in tests (fake server); null = the default client of package:http.
  final http.Client? _client;

  Future<http.Response> _get(Uri u, Map<String, String> h) =>
      _client?.get(u, headers: h) ?? http.get(u, headers: h);
  Future<http.Response> _post(Uri u, Map<String, String> h, Object body) =>
      _client?.post(u, headers: h, body: body) ??
      http.post(u, headers: h, body: body);

  bool get loggedIn => settings.token != null;
  String get base => settings.serverUrl;

  Map<String, String> get _headers => {
    'Content-Type': 'application/json',
    if (settings.token != null) 'Authorization': 'Bearer ${settings.token}',
  };

  Uri _u(String path, [Map<String, String>? q]) =>
      Uri.parse('$base$path').replace(queryParameters: q);

  Future<Map<String, dynamic>> _decode(http.Response r) async {
    Map<String, dynamic> body;
    try {
      final d = jsonDecode(utf8.decode(r.bodyBytes));
      body = d is Map<String, dynamic> ? d : {'data': d};
    } catch (_) {
      throw ApiException(
        'پاسخ نامعتبر از سرور ({0})'.trArgs([r.statusCode]),
        r.statusCode,
      );
    }
    if (r.statusCode >= 400) {
      throw ApiException(
        (body['error'] ?? 'خطای {0}'.trArgs([r.statusCode])).toString(),
        r.statusCode,
      );
    }
    return body;
  }

  Future<Map<String, dynamic>> get(
    String path, [
    Map<String, String>? q,
  ]) async => _decode(
    await _get(_u(path, q), _headers).timeout(const Duration(seconds: 60)),
  );

  Future<Map<String, dynamic>> post(String path, Object? body, {Duration timeout = const Duration(seconds: 120)}) async =>
      _decode(await _post(_u(path), _headers, jsonEncode(body ?? {})).timeout(timeout));

  // ---- auth ----
  Future<void> login(String serverUrl, String username, String password) async {
    settings.serverUrl = serverUrl;
    settings.token = null;
    final r = await post('/api/login', {
      'username': username,
      'password': password,
      'device': 'TaskMAN app',
    });
    settings.token = r['token'] as String;
    settings.username = username;
    settings.applyInterface();
    settings.syncCursor = 0;
  }

  Future<void> logout() async {
    try {
      await post('/api/logout', {});
    } catch (_) {}
    settings.token = null;
  }

  // ---- tools (same operations as MCP) ----
  Future<Map<String, dynamic>> tool(
    String name, [
    Map<String, dynamic>? args,
  ]) => post('/api/tools/$name', args ?? {});

  Future<Map<String, dynamic>> batch(Map<String, dynamic> body) =>
      post('/api/batch', body);

  // ---- agents ----
  Future<List<Map<String, dynamic>>> agents() async =>
      ((await get('/api/agents'))['agents'] as List)
          .cast<Map<String, dynamic>>();

  Future<Map<String, dynamic>> createAgentToken(
    String name,
    String kind,
    List<String> scopes,
    List<String>? projectIds,
  ) => post('/api/agents', {
    'name': name,
    'kind': kind,
    'scopes': scopes,
    'project_ids': ?projectIds,
  });

  Future<void> revokeToken(int id) => post('/api/tokens/$id/revoke', {});

  /// What an AI connection may do (API key, OAuth connector, its sandbox token — all at once). projectIds null = all.
  Future<Map<String, dynamic>> setAgentAccess(
    int id,
    List<String> scopes,
    List<String>? projectIds,
  ) => post('/api/agents/$id/access', {
    'scopes': scopes,
    'project_ids': projectIds,
  });

  String contextUrl(String readOnlyToken, String? projectId) => _u(
    '/api/context.md',
    {'token': readOnlyToken, 'project_id': ?projectId},
  ).toString();

  // ---- uploads / downloads ----

  /// Chunked upload (1 MB pieces, retried, verified with SHA-256 on the server): works for any file size
  /// regardless of the host's upload limit.
  Future<Map<String, dynamic>> _chunkedUpload(
    Uint8List bytes,
    String name,
    Map<String, dynamic> finish, {
    void Function(double)? onProgress,
  }) async {
    const chunk = 1024 * 1024;
    final rnd = Random.secure();
    final uploadId = List.generate(
      16,
      (_) => rnd.nextInt(256).toRadixString(16).padLeft(2, '0'),
    ).join();
    final total = bytes.isEmpty ? 1 : (bytes.length + chunk - 1) ~/ chunk;
    for (var i = 0; i < total; i++) {
      final part = bytes.sublist(i * chunk, min((i + 1) * chunk, bytes.length));
      for (var attempt = 1; ; attempt++) {
        try {
          await _multipartRaw(
            '/api/upload/chunk',
            {'upload_id': uploadId, 'index': '$i'},
            'chunk',
            part,
            'chunk',
          );
          break;
        } on ApiException {
          if (attempt >= 4) rethrow;
          await Future.delayed(Duration(seconds: attempt));
        } catch (_) {
          if (attempt >= 4) {
            throw ApiException('اتصال قطع شد؛ دوباره امتحان کنید'.tr);
          }
          await Future.delayed(Duration(seconds: attempt));
        }
      }
      onProgress?.call((i + 1) / total);
    }
    return post('/api/upload/finish', {
      'upload_id': uploadId,
      'total': total,
      'name': name,
      'size': bytes.length,
      'sha256': crypto.sha256.convert(bytes).toString(),
      ...finish,
    });
  }

  Future<Map<String, dynamic>> restoreProjectBackup(
    Uint8List bytes,
    String name,
  ) => _multipartRaw('/api/backups/restore', {}, 'file', bytes, name);

  Future<Map<String, dynamic>> _multipartRaw(
    String path,
    Map<String, String> fields,
    String field,
    List<int> bytes,
    String name,
  ) async {
    final req = http.MultipartRequest('POST', _u(path))
      ..headers['Authorization'] = 'Bearer ${settings.token}'
      ..fields.addAll(fields)
      ..files.add(http.MultipartFile.fromBytes(field, bytes, filename: name));
    final res = await http.Response.fromStream(
      await (_client?.send(req) ?? req.send()).timeout(
        const Duration(minutes: 5),
      ),
    );
    return _decode(res);
  }

  /// One piece of a resumable chunked upload (any order, re-sending a piece is harmless).
  /// Network failures are thrown as they are (not ApiException) so callers can tell "offline" from "refused".
  Future<Map<String, dynamic>> uploadChunk(
    String uploadId,
    int index,
    List<int> bytes,
  ) => _multipartRaw(
    '/api/upload/chunk',
    {'upload_id': uploadId, 'index': '$index'},
    'chunk',
    bytes,
    'chunk',
  );

  /// Assembles the chunks: {upload_id,total,name,size,sha256,target,…}. 409 = missing chunks (listed in the error).
  Future<Map<String, dynamic>> finishUpload(Map<String, dynamic> body) =>
      post('/api/upload/finish', body);

  /// People a task can be assigned to (GET /api/people[?project_id=]).
  Future<List<Map<String, dynamic>>> people({String? projectId}) async {
    final r = await get(
      '/api/people',
      projectId == null ? null : {'project_id': projectId},
    );
    final list = r['people'] ?? r['data'] ?? const [];
    return (list as List)
        .whereType<Map>()
        .map((m) => m.cast<String, dynamic>())
        .toList();
  }

  Future<Map<String, dynamic>> uploadAttachment(
    Uint8List bytes,
    String name, {
    required String id,
    String? taskId,
    String? phone,
    int? recordedAt,
    String? kind,
    void Function(double)? onProgress,
  }) => _chunkedUpload(bytes, name, {
    'target': 'attachment',
    'attachment_id': id,
    'kind': ?kind,
    'task_id': ?taskId,
    'phone': ?phone,
    'recorded_at': ?recordedAt,
  }, onProgress: onProgress);

  Future<Map<String, dynamic>> uploadProjectFile(
    String projectId,
    String path,
    Uint8List bytes,
    String name, {
    String? message,
    void Function(double)? onProgress,
  }) => _chunkedUpload(bytes, name, {
    'target': 'file',
    'project_id': projectId,
    'path': path,
    'message': ?message,
  }, onProgress: onProgress);

  Future<Uint8List> download(String path, [Map<String, String>? q]) async {
    final r = await _get(
      _u(path, q),
      _headers,
    ).timeout(const Duration(minutes: 5));
    if (r.statusCode >= 400) {
      await _decode(r);
    }
    return r.bodyBytes;
  }
}
