import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:shamsi_date/shamsi_date.dart';

import '../models.dart';
import '../store.dart';
import '../task_logic.dart';
import '../l10n.dart';
import 'common.dart';
import 'task_meta.dart';

/// Drag source for a task: plain drag with a mouse (web), long-press drag on touch screens.
Widget draggableTask(BuildContext context, Task t, Widget child, {double width = 260, bool? longPress}) {
  final feedback = Material(
    elevation: 6,
    borderRadius: BorderRadius.circular(8),
    child: SizedBox(
      width: width,
      child: Padding(
        padding: const EdgeInsets.all(10),
        child: Text(t.title, maxLines: 2, overflow: TextOverflow.ellipsis),
      ),
    ),
  );
  final dimmed = Opacity(opacity: 0.35, child: child);
  if (longPress ?? !kIsWeb) {
    return LongPressDraggable<Task>(data: t, feedback: feedback, childWhenDragging: dimmed, child: child);
  }
  return Draggable<Task>(data: t, feedback: feedback, childWhenDragging: dimmed, child: child);
}

// ---------------------------------------------------------------- kanban
class KanbanView extends StatelessWidget {
  const KanbanView({super.key, required this.tasks, this.longPressDrag});
  final List<Task> tasks;
  final bool? longPressDrag;

  @override
  Widget build(BuildContext context) {
    final state = context.read<AppState>();
    return LayoutBuilder(builder: (context, c) {
      // Columns fill a wide screen; on a phone each column is most of the width and the board scrolls sideways.
      final colW = c.maxWidth >= 6 * 240 ? c.maxWidth / 6 : (c.maxWidth * 0.8).clamp(240.0, 320.0);
      return ListView(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.all(8),
        children: [
          for (final s in taskStatuses)
            SizedBox(
              width: colW,
              child: DragTarget<Task>(
                key: ValueKey('kanban-$s'),
                onWillAcceptWithDetails: (d) => d.data.status != s,
                onAcceptWithDetails: (d) => changeStatus(context, state, d.data, s),
                builder: (context, cand, _) {
                  final col = tasks.where((t) => t.status == s).toList();
                  return Container(
                    margin: const EdgeInsets.symmetric(horizontal: 4),
                    decoration: BoxDecoration(
                      color: cand.isNotEmpty
                          ? Theme.of(context).colorScheme.primaryContainer.withValues(alpha: 0.5)
                          : Theme.of(context).colorScheme.surfaceContainerHighest.withValues(alpha: 0.4),
                      borderRadius: BorderRadius.circular(12),
                    ),
                    child: Column(children: [
                      Padding(
                        padding: const EdgeInsets.all(8),
                        child: Row(children: [
                          Icon(taskStatusIcon(s), size: 18, color: taskStatusColor(context, s)),
                          const SizedBox(width: 6),
                          Expanded(child: Text(taskStatusLabels[s]!, style: Theme.of(context).textTheme.titleSmall)),
                          Text(faDigits(col.length)),
                        ]),
                      ),
                      Expanded(
                        child: ListView(
                          children: [
                            for (final t in col)
                              draggableTask(context, t, TaskCard(t, compact: true), width: colW - 16, longPress: longPressDrag),
                          ],
                        ),
                      ),
                    ]),
                  );
                },
              ),
            ),
        ],
      );
    });
  }
}

// ---------------------------------------------------------------- Eisenhower
Map<String, (String, String, Color)> get eisenhowerLabels => {
  'do': ('انجام فوری'.tr, 'فوری و مهم'.tr, Colors.red),
  'plan': ('برنامه‌ریزی'.tr, 'مهم، غیرفوری'.tr, Colors.blue),
  'delegate': ('واگذاری'.tr, 'فوری، کم‌اهمیت'.tr, Colors.orange),
  'drop': ('حذف یا بعداً'.tr, 'نه فوری نه مهم'.tr, Colors.grey),
};

class EisenhowerView extends StatelessWidget {
  const EisenhowerView({super.key, required this.tasks, this.longPressDrag});
  final List<Task> tasks;
  final bool? longPressDrag;

  @override
  Widget build(BuildContext context) {
    final state = context.read<AppState>();
    final now = DateTime.now();
    final groups = {for (final q in eisenhowerLabels.keys) q: <Task>[]};
    for (final t in tasks.where(isOpenTask)) {
      groups[eisenhowerQuadrant(t, now: now)]!.add(t);
    }
    for (final l in groups.values) {
      l.sort((a, b) => importantCompare(a, b, now: now));
    }
    Widget cell(String q) {
      final (title, sub, color) = eisenhowerLabels[q]!;
      return DragTarget<Task>(
        key: ValueKey('eisen-$q'),
        onWillAcceptWithDetails: (d) => eisenhowerQuadrant(d.data) != q,
        onAcceptWithDetails: (d) async {
          moveToQuadrant(d.data, q);
          await state.saveTask(d.data);
        },
        builder: (context, cand, _) => Container(
          margin: const EdgeInsets.all(4),
          decoration: BoxDecoration(
            color: color.withValues(alpha: cand.isNotEmpty ? 0.25 : 0.08),
            border: Border.all(color: color.withValues(alpha: 0.5)),
            borderRadius: BorderRadius.circular(12),
          ),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(10, 8, 10, 2),
              child: Row(children: [
                Expanded(child: Text(title, style: Theme.of(context).textTheme.titleSmall?.copyWith(color: color))),
                Text(faDigits(groups[q]!.length)),
              ]),
            ),
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: 10),
              child: Text(sub, style: Theme.of(context).textTheme.bodySmall),
            ),
            Expanded(
              child: ListView(children: [
                for (final t in groups[q]!) draggableTask(context, t, TaskCard(t, compact: true), longPress: longPressDrag),
              ]),
            ),
          ]),
        ),
      );
    }

    return Padding(
      padding: const EdgeInsets.all(4),
      child: Column(children: [
        Expanded(child: Row(children: [Expanded(child: cell('do')), Expanded(child: cell('plan'))])),
        Expanded(child: Row(children: [Expanded(child: cell('delegate')), Expanded(child: cell('drop'))])),
      ]),
    );
  }
}

// ---------------------------------------------------------------- calendar (Jalali month)
List<String> get jalaliMonthNames => [
  'فروردین'.tr,
  'اردیبهشت'.tr,
  'خرداد'.tr,
  'تیر'.tr,
  'مرداد'.tr,
  'شهریور'.tr,
  'مهر'.tr,
  'آبان'.tr,
  'آذر'.tr,
  'دی'.tr,
  'بهمن'.tr,
  'اسفند'.tr,
];

/// Short Saturday-first weekday headers.
List<String> get weekdayShort => ['ش'.tr, 'ی'.tr, 'د'.tr, 'س'.tr, 'چ'.tr, 'پ'.tr, 'ج'.tr];

class CalendarView extends StatefulWidget {
  const CalendarView({super.key, required this.tasks, this.longPressDrag});
  final List<Task> tasks;
  final bool? longPressDrag;
  @override
  State<CalendarView> createState() => _CalendarViewState();
}

class _CalendarViewState extends State<CalendarView> {
  late Jalali month = Jalali.now().withDay(1);
  DateTime selected = dayStart(DateTime.now());

  Future<void> _moveTo(AppState state, Task t, DateTime day) async {
    final old = t.dueAt == null ? null : DateTime.fromMillisecondsSinceEpoch(t.dueAt!);
    t.dueAt = DateTime(day.year, day.month, day.day, old?.hour ?? 0, old?.minute ?? 0).millisecondsSinceEpoch;
    await state.saveTask(t);
  }

  @override
  Widget build(BuildContext context) {
    final state = context.read<AppState>();
    final theme = Theme.of(context);
    final first = month.toDateTime();
    final lead = satIndex(first);
    final days = month.monthLength;
    final byDay = <int, List<Task>>{};
    for (final t in widget.tasks) {
      if (t.dueAt == null) continue;
      final j = Jalali.fromDateTime(DateTime.fromMillisecondsSinceEpoch(t.dueAt!));
      if (j.year == month.year && j.month == month.month) (byDay[j.day] ??= []).add(t);
    }
    final dayList = widget.tasks.where((t) => isDueOn(t, selected)).toList()
      ..sort((a, b) => (a.dueAt ?? 0).compareTo(b.dueAt ?? 0));
    final undated = widget.tasks.where((t) => t.dueAt == null && isOpenTask(t)).toList();
    final today = dayStart(DateTime.now());

    final grid = Column(children: [
      Row(children: [
        IconButton(
          tooltip: 'ماه قبل'.tr,
          icon: const Icon(Icons.chevron_left),
          onPressed: () => setState(() => month = month.addMonths(-1).withDay(1)),
        ),
        Expanded(
          child: Text(
            '${jalaliMonthNames[month.month - 1]} ${faDigits(month.year)}',
            textAlign: TextAlign.center,
            style: theme.textTheme.titleMedium,
          ),
        ),
        TextButton(
          onPressed: () => setState(() {
            month = Jalali.now().withDay(1);
            selected = today;
          }),
          child: Text('امروز'.tr),
        ),
        IconButton(
          tooltip: 'ماه بعد'.tr,
          icon: const Icon(Icons.chevron_right),
          onPressed: () => setState(() => month = month.addMonths(1).withDay(1)),
        ),
      ]),
      Row(children: [
        for (final w in weekdayShort)
          Expanded(child: Center(child: Text(w, style: theme.textTheme.bodySmall))),
      ]),
      GridView.count(
        crossAxisCount: 7,
        shrinkWrap: true,
        physics: const NeverScrollableScrollPhysics(),
        childAspectRatio: 1.1,
        children: [
          for (var i = 0; i < lead; i++) const SizedBox.shrink(),
          for (var d = 1; d <= days; d++)
            Builder(builder: (context) {
              final date = month.withDay(d).toDateTime();
              final list = byDay[d] ?? const <Task>[];
              final isSel = date == selected;
              final late = list.any((t) => isOverdue(t));
              return DragTarget<Task>(
                key: ValueKey('cal-$d'),
                onAcceptWithDetails: (det) => _moveTo(state, det.data, date),
                builder: (context, cand, _) => InkWell(
                  onTap: () => setState(() => selected = date),
                  child: Container(
                    margin: const EdgeInsets.all(2),
                    decoration: BoxDecoration(
                      color: cand.isNotEmpty
                          ? theme.colorScheme.primaryContainer
                          : isSel
                          ? theme.colorScheme.secondaryContainer
                          : null,
                      border: date == today ? Border.all(color: theme.colorScheme.primary) : null,
                      borderRadius: BorderRadius.circular(8),
                    ),
                    child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
                      Text(faDigits(d), style: TextStyle(color: satIndex(date) == 6 ? Colors.red : null)),
                      if (list.isNotEmpty)
                        Container(
                          padding: const EdgeInsets.symmetric(horizontal: 5),
                          decoration: BoxDecoration(
                            color: late ? Colors.red : theme.colorScheme.primary,
                            borderRadius: BorderRadius.circular(8),
                          ),
                          child: Text(
                            faDigits(list.length),
                            style: TextStyle(fontSize: 10, color: theme.colorScheme.onPrimary),
                          ),
                        ),
                    ]),
                  ),
                ),
              );
            }),
        ],
      ),
      if (undated.isNotEmpty) ...[
        Align(
          alignment: AlignmentDirectional.centerStart,
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 8),
            child: Text('بدون موعد — برای تعیین تاریخ روی یک روز بکشید'.tr, style: theme.textTheme.bodySmall),
          ),
        ),
        SizedBox(
          height: 44,
          child: ListView(
            scrollDirection: Axis.horizontal,
            padding: const EdgeInsets.symmetric(horizontal: 8),
            children: [
              for (final t in undated.take(40))
                Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 3),
                  child: draggableTask(
                    context,
                    t,
                    ActionChip(label: Text(t.title, overflow: TextOverflow.ellipsis), onPressed: () => openTask(context, t.id)),
                    longPress: widget.longPressDrag,
                  ),
                ),
            ],
          ),
        ),
      ],
    ]);

    final list = Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Padding(
        padding: const EdgeInsets.all(8),
        child: Text(jDate(selected.millisecondsSinceEpoch), style: theme.textTheme.titleSmall),
      ),
      if (dayList.isEmpty)
        Padding(padding: const EdgeInsets.all(16), child: Text('در این روز تسکی نیست'.tr, textAlign: TextAlign.center))
      else
        for (final t in dayList) draggableTask(context, t, TaskCard(t), longPress: widget.longPressDrag),
    ]);

    return LayoutBuilder(builder: (context, c) {
      if (c.maxWidth >= 900) {
        return Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          SizedBox(width: 520, child: SingleChildScrollView(child: grid)),
          const VerticalDivider(width: 1),
          Expanded(child: SingleChildScrollView(child: list)),
        ]);
      }
      return ListView(children: [grid, const Divider(), list]);
    });
  }
}
