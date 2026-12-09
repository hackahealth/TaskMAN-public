import 'models.dart';

/// One local notification to schedule for a task reminder.
class PlannedReminder {
  const PlannedReminder({
    required this.id,
    required this.taskId,
    required this.fireAt,
    required this.title,
    required this.minutesBefore,
  });

  /// Stable notification id (same task + time → same id, so rescheduling never duplicates).
  final int id;
  final String taskId;
  final int fireAt;
  final String title;

  /// null for a manual reminder (remind_at).
  final int? minutesBefore;

  @override
  String toString() => 'PlannedReminder($taskId @ $fireAt, $minutesBefore)';
}

/// Default offsets when a task has none and the person set nothing: a day and an hour before the due time.
const defaultRemindOffsets = [1440, 60];

/// 31-bit FNV-1a hash: Android notification ids are ints; ids below 1000 are left for other notifications.
int reminderNotificationId(String taskId, int fireAt) {
  var h = 0x811c9dc5;
  for (final c in '$taskId@$fireAt'.codeUnits) {
    h ^= c;
    h = (h * 0x01000193) & 0x7fffffff;
  }
  return h < 1000 ? h + 1000 : h;
}

/// Reminders this device should schedule: open tasks assigned to me (or mine without assignees) — from due_at minus
/// each remind offset (task's own, else [defaults]) and the manual remind_at. Only future times within [horizon],
/// at most [limit] (Android caps pending alarms), earliest first.
List<PlannedReminder> planReminders(
  Iterable<Task> tasks, {
  required int now,
  required bool Function(Task) isMine,
  List<int> defaults = defaultRemindOffsets,
  int? myPersonId,
  Duration horizon = const Duration(days: 30),
  int limit = 60,
}) {
  final end = now + horizon.inMilliseconds;
  final out = <PlannedReminder>[];
  for (final t in tasks) {
    if (t.deleted || t.isClosed || !isMine(t)) continue;
    if (myPersonId != null &&
        t.assignMode == 'all' &&
        t.doneIds.contains(myPersonId)) {
      continue;
    }
    final times = <int, int?>{};
    final due = t.dueAt;
    if (due != null) {
      for (final m in t.remindOffsets ?? defaults) {
        if (m < 0) continue;
        times[due - m * 60000] = m;
      }
    }
    if (t.remindAt != null) times[t.remindAt!] = null;
    for (final e in times.entries) {
      if (e.key <= now || e.key > end) continue;
      out.add(
        PlannedReminder(
          id: reminderNotificationId(t.id, e.key),
          taskId: t.id,
          fireAt: e.key,
          title: t.title,
          minutesBefore: e.value,
        ),
      );
    }
  }
  out.sort((a, b) => a.fireAt.compareTo(b.fireAt));
  return out.length > limit ? out.sublist(0, limit) : out;
}
