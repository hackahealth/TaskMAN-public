import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:shared_preferences/shared_preferences.dart';

import 'l10n.dart';

class Settings {
  Settings(this._p);
  final SharedPreferences _p;

  static Future<Settings> load() async =>
      Settings(await SharedPreferences.getInstance());

  /// Your own TaskMAN server, e.g. https://task.example.com (asked on the login page)
  String get serverUrl => _p.getString('serverUrl') ?? _defaultServer;

  /// The web app is served from `{server}/app/`, so in the browser the server is the parent URL.
  static String get _defaultServer {
    if (kIsWeb) {
      final u = Uri.base.resolve('../').toString();
      return u.endsWith('/') ? u.substring(0, u.length - 1) : u;
    }
    return '';
  }

  set serverUrl(String v) =>
      _p.setString('serverUrl', v.trim().replaceAll(RegExp(r'/+$'), ''));

  String? get token => _p.getString('token');
  set token(String? v) =>
      v == null ? _p.remove('token') : _p.setString('token', v);

  String? get username => _p.getString('username');
  set username(String? v) =>
      v == null ? _p.remove('username') : _p.setString('username', v);

  String? get accessStamp => _p.getString('accessStamp');
  set accessStamp(String? v) =>
      v == null ? _p.remove('accessStamp') : _p.setString('accessStamp', v);

  // ---- interface language, calendar and digits: kept per account and server ----
  String get _uiScope => '$serverUrl|${username ?? ''}';
  String _ui(String k, String d) =>
      _p.getString('ui.$k.$_uiScope') ?? _p.getString('ui.$k') ?? d;
  void _setUi(String k, String v) {
    _p.setString('ui.$k.$_uiScope', v);
    _p.setString('ui.$k', v); // last choice on this device: used on the login page
  }

  String get language => _ui('lang', 'fa');
  String get calendar => _ui('calendar', 'jalali');
  String get digits => _ui('digits', 'fa');

  void setInterface({String? language, String? calendar, String? digits}) {
    if (language != null) _setUi('lang', language);
    if (calendar != null) _setUi('calendar', calendar);
    if (digits != null) _setUi('digits', digits);
    applyInterface();
  }

  /// Load this account's choices into the running app (after start and after sign-in).
  void applyInterface() =>
      L10n.apply(lang: language, calendar: calendar, digits: digits);

  int get syncCursor => _p.getInt('syncCursor') ?? 0;
  set syncCursor(int v) => _p.setInt('syncCursor', v);

  int? get lastSyncAt => _p.getInt('lastSyncAt');
  set lastSyncAt(int? v) =>
      v == null ? _p.remove('lastSyncAt') : _p.setInt('lastSyncAt', v);

  // ---- Android capture ----
  bool get callsEnabled => _p.getBool('callsEnabled') ?? false;
  set callsEnabled(bool v) => _p.setBool('callsEnabled', v);

  /// Create Inbox tasks for calls/SMS from numbers that belong to no project.
  bool get unknownToInbox => _p.getBool('unknownToInbox') ?? false;
  set unknownToInbox(bool v) => _p.setBool('unknownToInbox', v);

  bool get smsEnabled => _p.getBool('smsEnabled') ?? false;
  set smsEnabled(bool v) => _p.setBool('smsEnabled', v);

  bool get recordingsEnabled => _p.getBool('recordingsEnabled') ?? false;
  set recordingsEnabled(bool v) => _p.setBool('recordingsEnabled', v);

  String get recordingsDir =>
      _p.getString('recordingsDir') ?? '/storage/emulated/0/Recordings/Call';
  set recordingsDir(String v) => _p.setString('recordingsDir', v);

  /// After each call ends, show a notification asking for notes about the call.
  bool get callNotesPrompt => _p.getBool('callNotesPrompt') ?? true;
  set callNotesPrompt(bool v) => _p.setBool('callNotesPrompt', v);

  int get lastCallTs => _p.getInt('lastCallTs') ?? 0;
  set lastCallTs(int v) => _p.setInt('lastCallTs', v);

  int get lastSmsTs => _p.getInt('lastSmsTs') ?? 0;
  set lastSmsTs(int v) => _p.setInt('lastSmsTs', v);

  int get lastRecordingTs => _p.getInt('lastRecordingTs') ?? 0;
  set lastRecordingTs(int v) => _p.setInt('lastRecordingTs', v);

  Set<String> get processedRecordings =>
      (_p.getStringList('processedRecordings') ?? const []).toSet();
  set processedRecordings(Set<String> v) {
    final list = v.toList();
    // keep the list bounded
    _p.setStringList(
      'processedRecordings',
      list.length > 3000 ? list.sublist(list.length - 3000) : list,
    );
  }
}
