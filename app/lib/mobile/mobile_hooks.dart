import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

import '../store.dart';
import 'home_widgets.dart';
import 'reminders.dart';

/// Glue between the store and the phone: keeps the home-screen widgets and the reminder notifications in step
/// with the tasks (after local edits and after every sync), and routes widget/notification taps into the app.
class MobileHooks {
  static const _channel = MethodChannel('ir.tapik.taskman/widgets');
  static AppState? _state;
  static Timer? _debounce;
  static void Function(String taskId)? _openTask;
  static void Function(String mode)? _openCapture;

  static bool get supported =>
      !kIsWeb && defaultTargetPlatform == TargetPlatform.android;

  /// Call once from the app shell (after the first frame is fine).
  static Future<void> attach(
    AppState state, {
    required void Function(String taskId) openTask,
    required void Function(String mode) openCapture,
  }) async {
    if (!supported) return;
    _openTask = openTask;
    _openCapture = openCapture;
    if (_state != state) {
      _state?.removeListener(_changed);
      _state = state;
      state.addListener(_changed);
    }
    _channel.setMethodCallHandler((call) async {
      final arg = call.arguments?.toString();
      if (arg == null || arg.isEmpty) return;
      if (call.method == 'openTask') _openTask?.call(arg);
      if (call.method == 'quickCapture') _openCapture?.call(arg);
    });
    Reminders.onOpenTask = openTask;
    await Reminders.init();
    final fromReminder = Reminders.launchTaskId;
    Reminders.launchTaskId = null;
    if (fromReminder != null) openTask(fromReminder);
    try {
      final launch = await _channel.invokeMapMethod<String, Object?>(
        'launchAction',
      );
      final task = launch?['task']?.toString();
      final capture = launch?['capture']?.toString();
      if (task != null && task.isNotEmpty) openTask(task);
      if (capture != null && capture.isNotEmpty) openCapture(capture);
    } catch (_) {}
    await resumed();
  }

  /// App came to the foreground: apply widget ticks and refresh everything.
  static Future<void> resumed() async {
    final s = _state;
    if (s == null) return;
    try {
      await HomeWidgets.applyPendingDone(s);
    } catch (e) {
      if (kDebugMode) debugPrint('widget queue: $e');
    }
    _changed();
  }

  static void _changed() {
    _debounce?.cancel();
    _debounce = Timer(const Duration(seconds: 2), () async {
      final s = _state;
      if (s == null) return;
      await HomeWidgets.publish(s);
      await Reminders.reschedule(s);
    });
  }
}
