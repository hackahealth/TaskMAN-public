import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:timezone/timezone.dart' as tz;

import '../l10n.dart';
import '../models.dart';
import '../reminder_plan.dart';
import '../store.dart';
import '../ui/common.dart' show jDate;

/// Task reminders as local notifications (Android). Scheduled on the device from due_at / remind_offsets / remind_at
/// for tasks assigned to me, so they fire offline too; rescheduled after every change or sync, cancelled when a task
/// is done. No-op on the web.
class Reminders {
  static final _plugin = FlutterLocalNotificationsPlugin();
  static bool _ready = false;
  static const _channelId = 'task_reminders';

  /// Opens a task page (set by the app shell). Called when a reminder is tapped.
  static void Function(String taskId)? onOpenTask;

  /// Task id of the reminder that launched the app (read once by the shell).
  static String? launchTaskId;

  static bool get supported =>
      !kIsWeb && defaultTargetPlatform == TargetPlatform.android;

  static Future<void> init() async {
    if (!supported || _ready) return;
    try {
      await _plugin.initialize(
        settings: const InitializationSettings(
          android: AndroidInitializationSettings('@mipmap/ic_launcher'),
        ),
        onDidReceiveNotificationResponse: (r) {
          final id = r.payload;
          if (id != null && id.isNotEmpty) onOpenTask?.call(id);
        },
      );
      final launch = await _plugin.getNotificationAppLaunchDetails();
      if (launch?.didNotificationLaunchApp == true) {
        launchTaskId = launch?.notificationResponse?.payload;
      }
      await _android?.createNotificationChannel(
        AndroidNotificationChannel(
          _channelId,
          'یادآوری تسک‌ها'.tr,
          description: 'یادآوری موعد تسک‌هایی که به شما سپرده شده'.tr,
          importance: Importance.high,
        ),
      );
      _ready = true;
    } catch (e) {
      if (kDebugMode) debugPrint('reminders init: $e');
    }
  }

  static AndroidFlutterLocalNotificationsPlugin? get _android => _plugin
      .resolvePlatformSpecificImplementation<
        AndroidFlutterLocalNotificationsPlugin
      >();

  /// Android 13+: asks for the notification permission once (when there is something to remind).
  static Future<void> _askOnce(AppState state) async {
    if (await state.db.kvGet('reminders.asked') != null) return;
    await state.db.kvSet('reminders.asked', '${nowMs()}');
    try {
      await _android?.requestNotificationsPermission();
    } catch (_) {}
  }

  /// Exact alarms need the "Alarms & reminders" permission on Android 12+; without it reminders are inexact
  /// (Android may delay them a few minutes). The settings page can call this to ask for it.
  static Future<bool> requestExactAlarms() async {
    if (!supported) return false;
    try {
      return await _android?.requestExactAlarmsPermission() ?? false;
    } catch (_) {
      return false;
    }
  }

  /// Person's default offsets (cached from the server's notify settings), else [defaultRemindOffsets].
  static Future<List<int>> defaults(AppState state) async =>
      intList(await state.db.kvGet('remind.default')) ?? defaultRemindOffsets;

  static String _body(PlannedReminder r, Task? t) {
    final due = t?.dueAt;
    final m = r.minutesBefore;
    if (due == null || m == null) return 'یادآوری'.tr;
    final when = m >= 1440 && m % 1440 == 0
        ? '{0} روز دیگر'.trArgs([L10n.num(m ~/ 1440)])
        : m >= 60 && m % 60 == 0
        ? '{0} ساعت دیگر'.trArgs([L10n.num(m ~/ 60)])
        : m == 0
        ? 'همین حالا'.tr
        : '{0} دقیقه دیگر'.trArgs([L10n.num(m)]);
    return '{0} · موعد {1}'.trArgs([when, jDate(due, time: true)]);
  }

  /// Recomputes the plan and updates the scheduled notifications (only the difference).
  static Future<void> reschedule(AppState state) async {
    if (!supported) return;
    await init();
    if (!_ready) return;
    final plan = planReminders(
      state.allTasks(),
      now: nowMs(),
      isMine: state.isMine,
      defaults: await defaults(state),
      myPersonId: state.myPersonId,
    );
    final before = <int, int>{};
    try {
      final raw = await state.db.kvGet('reminders.scheduled');
      if (raw != null) {
        (jsonDecode(raw) as Map).forEach(
          (k, v) => before[int.parse(k as String)] = (v as num).toInt(),
        );
      }
    } catch (_) {}
    final wanted = {for (final r in plan) r.id: r};
    for (final id in before.keys) {
      if (!wanted.containsKey(id)) {
        try {
          await _plugin.cancel(id: id);
        } catch (_) {}
      }
    }
    if (plan.isNotEmpty) await _askOnce(state);
    var exact = false;
    try {
      exact = await _android?.canScheduleExactNotifications() ?? false;
    } catch (_) {}
    final done = <String, int>{};
    for (final r in plan) {
      if (before[r.id] == r.fireAt) {
        done['${r.id}'] = r.fireAt;
        continue;
      }
      try {
        await _plugin.zonedSchedule(
          id: r.id,
          scheduledDate: tz.TZDateTime.fromMillisecondsSinceEpoch(
            tz.UTC,
            r.fireAt,
          ),
          notificationDetails: NotificationDetails(
            android: AndroidNotificationDetails(
              _channelId,
              'یادآوری تسک‌ها'.tr,
              importance: Importance.high,
              priority: Priority.high,
              category: AndroidNotificationCategory.reminder,
            ),
          ),
          androidScheduleMode: exact
              ? AndroidScheduleMode.exactAllowWhileIdle
              : AndroidScheduleMode.inexactAllowWhileIdle,
          title: r.title,
          body: _body(r, state.task(r.taskId)),
          payload: r.taskId,
        );
        done['${r.id}'] = r.fireAt;
      } catch (e) {
        if (kDebugMode) debugPrint('reminder schedule failed: $e');
      }
    }
    await state.db.kvSet('reminders.scheduled', jsonEncode(done));
  }
}
