import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../models.dart';
import '../store.dart';
import '../store17.dart';
import '../task_logic.dart';
import '../l10n.dart';
import 'common.dart';
import 'task_page.dart';

/// Labels for the 1.7 statuses (todo, doing, blocked, review, done, cancelled).
Map<String, String> get taskStatusLabels => {
  'todo': 'انجام نشده'.tr,
  'doing': 'در حال انجام'.tr,
  'blocked': 'مسدود'.tr,
  'review': 'منتظر بازبینی'.tr,
  'done': 'انجام شده'.tr,
  'cancelled': 'لغو شده'.tr,
};

Map<int, String> get priorityLabels => {
  0: 'کم'.tr,
  1: 'عادی'.tr,
  2: 'بالا'.tr,
  3: 'فوری'.tr,
};

Color taskStatusColor(BuildContext c, String status) => switch (status) {
  'done' => Colors.green,
  'doing' => Colors.orange,
  'blocked' => Colors.red,
  'review' => Colors.blue,
  'cancelled' => Colors.grey,
  _ => Theme.of(c).colorScheme.outline,
};

Color priorityColor(BuildContext c, int p) => switch (p) {
  3 => Colors.red,
  2 => Colors.deepOrange,
  0 => Theme.of(c).colorScheme.outline,
  _ => Theme.of(c).colorScheme.primary,
};

IconData taskStatusIcon(String s) => switch (s) {
  'done' => Icons.check_circle,
  'doing' => Icons.play_circle_outline,
  'blocked' => Icons.block,
  'review' => Icons.fact_check_outlined,
  'cancelled' => Icons.cancel_outlined,
  _ => Icons.radio_button_unchecked,
};

void openTask(BuildContext context, String id) =>
    Navigator.push(context, MaterialPageRoute(builder: (_) => TaskPage(taskId: id)));

String durationLabel(int seconds) {
  final h = seconds ~/ 3600, m = (seconds % 3600) ~/ 60;
  if (h == 0) return '{0} دقیقه'.trArgs([faDigits(m)]);
  return '{0} ساعت و {1} دقیقه'.trArgs([faDigits(h), faDigits(m)]);
}

String clockLabel(int seconds) {
  String two(int n) => n.toString().padLeft(2, '0');
  return faDigits('${seconds ~/ 3600}:${two((seconds % 3600) ~/ 60)}:${two(seconds % 60)}');
}

/// Due date (with time when it has one).
String dueLabel(int? ms) => ms == null ? '' : jDate(ms, time: !isDateOnly(ms));

/// Asks for the reason when a task is set to blocked, then changes the status.
Future<void> changeStatus(BuildContext context, AppState state, Task t, String status) async {
  if (status == 'blocked') {
    final why = await promptText(context, 'دلیل مسدود بودن'.tr, initial: t.blockedReason ?? '');
    if (why == null) return;
    t.blockedReason = why.trim().isEmpty ? null : why.trim();
  } else if (t.status == 'blocked') {
    t.blockedReason = null;
  }
  await state.setStatus(t, status);
}

/// Picks people (multi, or single when [single]).
Future<List<int>?> pickPeople(
  BuildContext context,
  List<Person> people,
  List<int> selected, {
  bool single = false,
  String? title,
}) {
  final sel = {...selected};
  return showDialog<List<int>>(
    context: context,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, set) => AlertDialog(
        title: Text(title ?? 'انتخاب افراد'.tr),
        content: SizedBox(
          width: 420,
          child: people.isEmpty
              ? Text('فهرست افراد هنوز دریافت نشده است.'.tr)
              : ListView(
                  shrinkWrap: true,
                  children: [
                    for (final p in people)
                      single
                          ? ListTile(
                              leading: CircleAvatar(child: Text(p.initials.isEmpty ? '?' : p.initials)),
                              title: Text(p.name),
                              selected: sel.contains(p.id),
                              trailing: sel.contains(p.id) ? const Icon(Icons.check) : null,
                              onTap: () => set(() {
                                final had = sel.contains(p.id);
                                sel.clear();
                                if (!had) sel.add(p.id);
                              }),
                            )
                          : CheckboxListTile(
                              value: sel.contains(p.id),
                              secondary: CircleAvatar(child: Text(p.initials.isEmpty ? '?' : p.initials)),
                              title: Text(p.name),
                              onChanged: (v) => set(() => v == true ? sel.add(p.id) : sel.remove(p.id)),
                            ),
                  ],
                ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: Text('انصراف'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, sel.toList()), child: Text('تأیید'.tr)),
        ],
      ),
    ),
  );
}

/// Date, then optional time. Returns ms (00:00 = whole day) or null when cancelled.
Future<int?> pickDateTime(BuildContext context, int? current, {bool withTime = true}) async {
  final init = current == null ? DateTime.now() : DateTime.fromMillisecondsSinceEpoch(current);
  final d = await showDatePicker(
    context: context,
    firstDate: DateTime(2020),
    lastDate: DateTime(2100),
    initialDate: init,
  );
  if (d == null) return null;
  if (!withTime || !context.mounted) return d.millisecondsSinceEpoch;
  final tm = await showTimePicker(
    context: context,
    initialTime: current == null || isDateOnly(current) ? const TimeOfDay(hour: 9, minute: 0) : TimeOfDay.fromDateTime(init),
    helpText: 'ساعت (اختیاری)'.tr,
    cancelText: 'تمام روز'.tr,
  );
  if (tm == null) return d.millisecondsSinceEpoch;
  return DateTime(d.year, d.month, d.day, tm.hour, tm.minute).millisecondsSinceEpoch;
}

/// One task in the dashboard / board views.
class TaskCard extends StatelessWidget {
  const TaskCard(
    this.t, {
    super.key,
    this.selected = false,
    this.selecting = false,
    this.onSelect,
    this.compact = false,
    this.showProject = true,
  });
  final Task t;
  final bool selected;
  final bool selecting;
  final VoidCallback? onSelect;
  final bool compact;
  final bool showProject;

  @override
  Widget build(BuildContext context) {
    final state = context.read<AppState>();
    final theme = Theme.of(context);
    final overdue = isOverdue(t);
    final project = state.project(t.projectId);
    final people = {for (final p in state.people()) p.id: p};
    final names = [for (final id in t.assigneeIds) people[id]?.name ?? '#$id'];
    final small = theme.textTheme.bodySmall;
    final meta = <Widget>[
      if (showProject && project != null)
        Text(project.name, style: small?.copyWith(color: theme.colorScheme.primary)),
      if (t.dueAt != null)
        Row(mainAxisSize: MainAxisSize.min, children: [
          Icon(Icons.event, size: 13, color: overdue ? Colors.red : theme.colorScheme.outline),
          const SizedBox(width: 2),
          Text(dueLabel(t.dueAt), style: small?.copyWith(color: overdue ? Colors.red : null)),
        ]),
      if (names.isNotEmpty) Text('👤 ${names.join('، ')}', style: small),
      if (t.assigneeName != null && names.isEmpty) Text('🤖 ${t.assigneeName}', style: small),
      if (t.checklist.isNotEmpty)
        Text('☑ ${faDigits(t.checklist.where((c) => c.d).length)}/${faDigits(t.checklist.length)}', style: small),
      for (final tag in t.tags) Text('#$tag', style: small?.copyWith(color: theme.colorScheme.tertiary)),
      if (t.delayRisk != null) Icon(Icons.warning_amber, size: 14, color: Colors.orange.shade800),
      if (t.recurrence != null) Icon(Icons.repeat, size: 14, color: theme.colorScheme.outline),
    ];
    return Card(
      margin: EdgeInsets.symmetric(horizontal: compact ? 2 : 8, vertical: 3),
      color: selected ? theme.colorScheme.primaryContainer : null,
      child: InkWell(
        onTap: selecting ? onSelect : () => openTask(context, t.id),
        onLongPress: onSelect,
        child: Padding(
          padding: EdgeInsets.symmetric(horizontal: 8, vertical: compact ? 4 : 6),
          child: Row(children: [
            if (selecting)
              Checkbox(value: selected, onChanged: (_) => onSelect?.call())
            else
              IconButton(
                visualDensity: VisualDensity.compact,
                tooltip: t.isDone ? 'باز کردن دوباره'.tr : 'انجام شد'.tr,
                icon: Icon(taskStatusIcon(t.status), color: taskStatusColor(context, t.status)),
                onPressed: () => state.setStatus(t, t.isDone ? 'todo' : 'done'),
              ),
            Container(width: 3, height: compact ? 28 : 34, color: priorityColor(context, t.priority)),
            const SizedBox(width: 8),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Row(children: [
                  Expanded(
                    child: Text(
                      t.title,
                      maxLines: compact ? 2 : 3,
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(
                        decoration: t.isDone || t.status == 'cancelled' ? TextDecoration.lineThrough : null,
                        fontWeight: t.priority >= 2 ? FontWeight.bold : null,
                      ),
                    ),
                  ),
                  if (t.starred) const Icon(Icons.star, size: 16, color: Colors.amber),
                ]),
                if (meta.isNotEmpty) Wrap(spacing: 8, runSpacing: 2, crossAxisAlignment: WrapCrossAlignment.center, children: meta),
                if (t.status == 'blocked' && (t.blockedReason ?? '').isNotEmpty)
                  Text('⛔ ${t.blockedReason}', style: small?.copyWith(color: Colors.red), maxLines: 2),
              ]),
            ),
          ]),
        ),
      ),
    );
  }
}
