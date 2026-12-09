import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../l10n.dart';
import '../models.dart';
import '../store.dart';
import '../ui/common.dart' show jDate;

/// Android home-screen widgets (native AppWidgetProviders in android/…/TaskListWidget.kt and QuickAddWidget.kt).
///
/// Data flow (works with the app closed):
///  * the app writes today + overdue tasks as JSON to SharedPreferences `widget.tasks` (native key
///    `flutter.widget.tasks`) and asks the widgets to redraw;
///  * ticking a task on the widget appends `{id, at}` to `widget.done` and hides the row at once; the app applies
///    the queue (status done, synced like any edit) on its next start/resume.
///  * quick-add buttons open the app at `/quick-capture?mode=text|voice|photo`.
class HomeWidgets {
  static const _channel = MethodChannel('ir.tapik.taskman/widgets');
  static const tasksKey = 'widget.tasks';
  static const doneKey = 'widget.done';

  static bool get supported =>
      !kIsWeb && defaultTargetPlatform == TargetPlatform.android;

  /// What the task list widget shows: my overdue tasks first, then today's (at most [max]).
  static Map<String, Object?> buildPayload(AppState s, {int max = 12}) {
    final overdue = s.dashboardOverdue();
    final today = s.dashboardToday();
    final items = <Map<String, Object?>>[];
    for (final t in [...overdue, ...today]) {
      if (items.length >= max) break;
      final project = s.project(t.projectId)?.name;
      final isLate = overdue.contains(t);
      items.add({
        'id': t.id,
        'title': t.title,
        'sub': [
          if (isLate) 'عقب‌افتاده'.tr,
          ?project,
          if (t.dueAt != null) jDate(t.dueAt, time: true),
        ].join(' · '),
        'overdue': isLate,
        'p': t.priority,
      });
    }
    return {
      'updated': nowMs(),
      'title': 'امروز و عقب‌افتاده'.tr,
      'empty': 'کاری برای امروز نیست'.tr,
      'more': overdue.length + today.length - items.length,
      'items': items,
    };
  }

  /// Writes the widget data and redraws the widgets. Safe to call often.
  static Future<void> publish(AppState s) async {
    if (!supported) return;
    try {
      final prefs = await SharedPreferences.getInstance();
      await prefs.setString(tasksKey, jsonEncode(buildPayload(s)));
      await _channel.invokeMethod('update');
    } catch (e) {
      if (kDebugMode) debugPrint('widget publish: $e');
    }
  }

  /// Applies tasks ticked on the widget while the app was closed. Returns how many were finished.
  static Future<int> applyPendingDone(
    AppState s, {
    SharedPreferences? prefs,
  }) async {
    final p = prefs ?? await SharedPreferences.getInstance();
    await p.reload();
    final raw = p.getString(doneKey);
    if (raw == null || raw.isEmpty) return 0;
    List<dynamic> list;
    try {
      list = jsonDecode(raw) as List;
    } catch (_) {
      await p.remove(doneKey);
      return 0;
    }
    final handled = <String>{};
    var n = 0;
    for (final e in list) {
      final id = e is Map ? e['id']?.toString() : e?.toString();
      if (id == null) continue;
      handled.add(id);
      final t = s.task(id);
      if (t == null || t.isClosed) continue;
      await s.setStatus(t, 'done');
      n++;
    }
    // Keep entries the widget added while we were applying.
    await p.reload();
    try {
      final now = (jsonDecode(p.getString(doneKey) ?? '[]') as List).where((e) {
        final id = e is Map ? e['id']?.toString() : e?.toString();
        return id != null && !handled.contains(id);
      }).toList();
      if (now.isEmpty) {
        await p.remove(doneKey);
      } else {
        await p.setString(doneKey, jsonEncode(now));
      }
    } catch (_) {
      await p.remove(doneKey);
    }
    return n;
  }
}
