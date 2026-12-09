import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:shamsi_date/shamsi_date.dart';

import '../api.dart';
import '../models.dart';
import '../store.dart';
import '../store17.dart';
import '../task_logic.dart';
import '../l10n.dart';
import 'attachment_hooks.dart';
import 'common.dart';
import 'quick_add_bar.dart';
import 'task_meta.dart';
import 'timer_widgets.dart';

String _shortId() => newId().replaceAll('-', '').substring(0, 8);

Widget sectionTitle(BuildContext context, String text, {List<Widget> actions = const []}) => Padding(
  padding: const EdgeInsets.only(top: 12, bottom: 4),
  child: Row(children: [
    Expanded(child: Text(text, style: Theme.of(context).textTheme.titleMedium)),
    ...actions,
  ]),
);

// ------------------------------------------------------------------ kind / visibility / status / priority / dates
class TaskPropsSection extends StatelessWidget {
  const TaskPropsSection(this.t, {super.key});
  final Task t;

  Future<void> _setKind(BuildContext context, AppState state, String kind) async {
    if (kind == 'project') {
      final pid = await pickProject(context, state);
      if (pid == null || pid.isEmpty) return;
      await state.moveTask(t, projectId: pid);
      t.kind = 'project';
    } else {
      if (t.projectId != null) await state.moveTask(t, projectId: null);
      t.kind = kind;
      if (kind == 'general' && t.visibility != 'team') t.visibility = 'private';
    }
    await state.saveTask(t);
  }

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final noProject = t.projectId == null;
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      Wrap(spacing: 8, runSpacing: 8, crossAxisAlignment: WrapCrossAlignment.center, children: [
        SegmentedButton<String>(
          showSelectedIcon: false,
          segments: [
            ButtonSegment(value: 'inbox', icon: const Icon(Icons.inbox_outlined, size: 18), label: Text('ورودی'.tr)),
            ButtonSegment(value: 'general', icon: const Icon(Icons.public, size: 18), label: Text('عمومی'.tr)),
            ButtonSegment(value: 'project', icon: const Icon(Icons.folder_outlined, size: 18), label: Text('پروژه'.tr)),
          ],
          selected: {t.kind},
          onSelectionChanged: (s) => _setKind(context, state, s.first),
        ),
        if (noProject && t.kind == 'general')
          SegmentedButton<String>(
            showSelectedIcon: false,
            segments: [
              ButtonSegment(value: 'private', icon: const Icon(Icons.lock_outline, size: 18), label: Text('خصوصی'.tr)),
              ButtonSegment(value: 'team', icon: const Icon(Icons.groups_outlined, size: 18), label: Text('تیمی'.tr)),
            ],
            selected: {t.visibility},
            onSelectionChanged: (s) async {
              t.visibility = s.first;
              if (s.first == 'private' && t.assigneeIds.length > 1) t.assigneeIds = [t.assigneeIds.first];
              await state.saveTask(t);
            },
          ),
      ]),
      const SizedBox(height: 8),
      Wrap(spacing: 6, runSpacing: 6, children: [
        for (final e in taskStatusLabels.entries)
          ChoiceChip(
            key: ValueKey('status-${e.key}'),
            avatar: Icon(taskStatusIcon(e.key), size: 16, color: taskStatusColor(context, e.key)),
            label: Text(e.value),
            selected: t.status == e.key,
            onSelected: (_) => changeStatus(context, state, t, e.key),
          ),
      ]),
      if (t.status == 'blocked')
        Padding(
          padding: const EdgeInsets.only(top: 6),
          child: ActionChip(
            avatar: const Icon(Icons.block, size: 16, color: Colors.red),
            label: Text((t.blockedReason ?? '').isEmpty ? 'دلیل مسدود بودن'.tr : t.blockedReason!),
            onPressed: () => changeStatus(context, state, t, 'blocked'),
          ),
        ),
      const SizedBox(height: 8),
      Wrap(spacing: 8, runSpacing: 8, crossAxisAlignment: WrapCrossAlignment.center, children: [
        DropdownButton<int>(
          value: t.priority.clamp(0, priorityMax),
          items: [
            for (final e in priorityLabels.entries)
              DropdownMenuItem(
                value: e.key,
                child: Row(mainAxisSize: MainAxisSize.min, children: [
                  Icon(Icons.flag, size: 16, color: priorityColor(context, e.key)),
                  const SizedBox(width: 4),
                  Text('اولویت {0}'.trArgs([e.value])),
                ]),
              ),
          ],
          onChanged: (v) => state.saveTask(t..priority = v ?? 1),
        ),
        FilterChip(
          avatar: Icon(t.starred ? Icons.star : Icons.star_border, size: 18, color: t.starred ? Colors.amber : null),
          showCheckmark: false,
          label: Text('مهم'.tr),
          selected: t.starred,
          onSelected: (v) => state.saveTask(t..starred = v),
        ),
        _dateChip(context, state, Icons.play_arrow_outlined, 'شروع'.tr, t.startAt, (v) => t.startAt = v),
        _dateChip(context, state, Icons.event, 'موعد'.tr, t.dueAt, (v) => t.dueAt = v, warn: isOverdue(t)),
        ActionChip(
          avatar: const Icon(Icons.hourglass_empty, size: 18),
          label: Text(t.estimateMin == null ? 'تخمین زمان'.tr : '${'تخمین'.tr}: ${durationLabel(t.estimateMin! * 60)}'),
          onPressed: () async {
            final s = await promptText(
              context,
              'تخمین زمان (دقیقه)'.tr,
              initial: t.estimateMin == null ? '' : '${t.estimateMin}',
            );
            if (s == null) return;
            await state.saveTask(t..estimateMin = int.tryParse(L10n.latinDigits(s.trim())));
          },
        ),
      ]),
      const SizedBox(height: 8),
      TagsEditor(t),
    ]);
  }

  Widget _dateChip(
    BuildContext context,
    AppState state,
    IconData icon,
    String label,
    int? value,
    void Function(int?) set, {
    bool warn = false,
  }) => InputChip(
    avatar: Icon(icon, size: 18, color: warn ? Colors.red : null),
    label: Text(value == null ? label : '$label: ${dueLabel(value)}', style: TextStyle(color: warn ? Colors.red : null)),
    onPressed: () async {
      final v = await pickDateTime(context, value);
      if (v == null) return;
      set(v);
      await state.saveTask(t);
    },
    onDeleted: value == null
        ? null
        : () async {
            set(null);
            await state.saveTask(t);
          },
  );
}

class TagsEditor extends StatelessWidget {
  const TagsEditor(this.t, {super.key});
  final Task t;
  @override
  Widget build(BuildContext context) {
    final state = context.read<AppState>();
    return Wrap(spacing: 6, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
      const Icon(Icons.sell_outlined, size: 18),
      for (final tag in t.tags)
        InputChip(
          label: Text(tag),
          onDeleted: () => state.saveTask(t..tags = ([...t.tags]..remove(tag))),
        ),
      ActionChip(
        avatar: const Icon(Icons.add, size: 16),
        label: Text('برچسب'.tr),
        onPressed: () async {
          final s = await promptText(context, 'برچسب جدید'.tr, hint: 'چند برچسب را با ویرگول جدا کنید'.tr);
          if (s == null) return;
          final add = s.split(RegExp('[,،]')).map((e) => e.trim()).where((e) => e.isNotEmpty && !t.tags.contains(e));
          if (add.isEmpty) return;
          await state.saveTask(t..tags = [...t.tags, ...add]);
        },
      ),
    ]);
  }
}

// ------------------------------------------------------------------ people
class TaskPeopleSection extends StatelessWidget {
  const TaskPeopleSection(this.t, {super.key});
  final Task t;

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final people = state.people(projectId: t.projectId);
    final byId = {for (final p in people) p.id: p};
    final single = t.projectId == null && t.visibility == 'private';
    Widget person(int id, {bool done = false}) => Chip(
      avatar: CircleAvatar(child: Text(byId[id]?.initials.isNotEmpty == true ? byId[id]!.initials : '?')),
      label: Text(byId[id]?.name ?? '#$id'),
      deleteIcon: done ? const Icon(Icons.check_circle, color: Colors.green, size: 18) : null,
      onDeleted: done ? () {} : null,
    );
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      Wrap(spacing: 6, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
        Text('مسئول:'.tr),
        for (final id in t.assigneeIds) person(id, done: t.doneIds.contains(id)),
        if (t.assigneeName != null) Chip(avatar: const Icon(Icons.smart_toy, size: 16), label: Text(t.assigneeName!)),
        ActionChip(
          avatar: const Icon(Icons.person_add_alt, size: 16),
          label: Text(t.assigneeIds.isEmpty ? 'تعیین'.tr : 'تغییر'.tr),
          onPressed: () async {
            final ids = await pickPeople(
              context,
              people,
              t.assigneeIds,
              single: single,
              title: single ? 'مسئول (تسک خصوصی فقط یک نفر)'.tr : 'مسئولان'.tr,
            );
            if (ids != null) await state.assign(t, ids);
          },
        ),
      ]),
      if (t.assigneeIds.length > 1)
        Padding(
          padding: const EdgeInsets.only(top: 4),
          child: SegmentedButton<String>(
            showSelectedIcon: false,
            segments: [
              ButtonSegment(value: 'first', label: Text('اولین نفر که تمام کند'.tr)),
              ButtonSegment(value: 'all', label: Text('همه باید تمام کنند'.tr)),
            ],
            selected: {t.assignMode},
            onSelectionChanged: (s) => state.assign(t, t.assigneeIds, mode: s.first),
          ),
        ),
      const SizedBox(height: 4),
      Wrap(spacing: 6, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
        Text('ناظران:'.tr),
        for (final id in t.watcherIds) person(id),
        ActionChip(
          avatar: const Icon(Icons.visibility_outlined, size: 16),
          label: Text('ناظر'.tr),
          onPressed: () async {
            final ids = await pickPeople(context, people, t.watcherIds, title: 'ناظران'.tr);
            if (ids != null) await state.saveTask(t..watcherIds = ids);
          },
        ),
      ]),
    ]);
  }
}

// ------------------------------------------------------------------ checklist
class ChecklistEditor extends StatefulWidget {
  const ChecklistEditor(this.t, {super.key});
  final Task t;
  @override
  State<ChecklistEditor> createState() => _ChecklistEditorState();
}

class _ChecklistEditorState extends State<ChecklistEditor> {
  final add = TextEditingController();

  @override
  void dispose() {
    add.dispose();
    super.dispose();
  }

  Future<void> _add(AppState state) async {
    final s = add.text.trim();
    if (s.isEmpty) return;
    widget.t.checklist = [...widget.t.checklist, ChecklistItem(id: _shortId(), t: s)];
    add.clear();
    await state.saveTask(widget.t);
  }

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final t = widget.t;
    final items = t.checklist;
    final done = items.where((c) => c.d).length;
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      sectionTitle(context, 'چک‌لیست'.tr, actions: [
        if (items.isNotEmpty) Text('${faDigits(done)}/${faDigits(items.length)}'),
      ]),
      if (items.isNotEmpty) LinearProgressIndicator(value: done / items.length),
      ReorderableListView(
        shrinkWrap: true,
        physics: const NeverScrollableScrollPhysics(),
        buildDefaultDragHandles: false,
        onReorderItem: (a, b) async {
          final l = [...items];
          l.insert(b, l.removeAt(a));
          await state.saveTask(t..checklist = l);
        },
        children: [
          for (var i = 0; i < items.length; i++)
            ListTile(
              key: ValueKey('cl-${items[i].id}'),
              dense: true,
              contentPadding: EdgeInsets.zero,
              leading: Checkbox(value: items[i].d, onChanged: (_) => state.toggleChecklist(t, items[i].id)),
              title: Text(
                items[i].t,
                style: TextStyle(decoration: items[i].d ? TextDecoration.lineThrough : null),
              ),
              onTap: () async {
                final s = await promptText(context, 'ویرایش مورد'.tr, initial: items[i].t);
                if (s == null || s.trim().isEmpty) return;
                items[i].t = s.trim();
                await state.saveTask(t..checklist = [...items]);
              },
              trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                IconButton(
                  icon: const Icon(Icons.close, size: 18),
                  tooltip: 'حذف'.tr,
                  onPressed: () => state.saveTask(t..checklist = ([...items]..removeAt(i))),
                ),
                ReorderableDragStartListener(index: i, child: const Icon(Icons.drag_handle)),
              ]),
            ),
        ],
      ),
      TextField(
        controller: add,
        decoration: InputDecoration(
          isDense: true,
          hintText: 'مورد جدید چک‌لیست'.tr,
          prefixIcon: const Icon(Icons.add),
        ),
        onSubmitted: (_) => _add(state),
      ),
    ]);
  }
}

// ------------------------------------------------------------------ recurrence
Future<Map<String, dynamic>?> editRecurrence(BuildContext context, Map<String, dynamic>? current, int? dueAt) async {
  final base = dueAt == null ? DateTime.now() : DateTime.fromMillisecondsSinceEpoch(dueAt);
  final r = <String, dynamic>{
    'freq': 'weekly',
    'every': 1,
    'weekdays': <int>[satIndex(base)],
    'month_day': null,
    'mode': 'calendar',
    'until': null,
    'count': null,
    ...?current,
  };
  r['weekdays'] = [...((r['weekdays'] as List?) ?? const []).map((e) => (e as num).toInt())];
  final every = TextEditingController(text: '${r['every'] ?? 1}');
  final monthDay = TextEditingController(text: r['month_day'] == null ? '' : '${r['month_day']}');
  final count = TextEditingController(text: r['count'] == null ? '' : '${r['count']}');
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, set) => AlertDialog(
        title: Text('تکرار'.tr),
        content: SizedBox(
          width: 460,
          child: SingleChildScrollView(
            child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, mainAxisSize: MainAxisSize.min, children: [
              DropdownButtonFormField<String>(
                initialValue: r['freq'] as String,
                decoration: InputDecoration(labelText: 'نوع تکرار'.tr),
                items: [
                  DropdownMenuItem(value: 'daily', child: Text('روزانه'.tr)),
                  DropdownMenuItem(value: 'weekly', child: Text('هفتگی'.tr)),
                  DropdownMenuItem(value: 'monthly', child: Text('ماهانه (روز ماه شمسی)'.tr)),
                  DropdownMenuItem(value: 'interval', child: Text('هر چند روز یک بار'.tr)),
                ],
                onChanged: (v) => set(() => r['freq'] = v),
              ),
              TextField(
                controller: every,
                keyboardType: TextInputType.number,
                decoration: InputDecoration(labelText: 'هر چند بار (فاصله)'.tr),
              ),
              if (r['freq'] == 'weekly') ...[
                const SizedBox(height: 8),
                Wrap(spacing: 4, runSpacing: 4, children: [
                  for (var i = 0; i < 7; i++)
                    FilterChip(
                      label: Text(weekdayNames[i]),
                      selected: (r['weekdays'] as List).contains(i),
                      onSelected: (v) => set(() {
                        final l = r['weekdays'] as List<int>;
                        v ? l.add(i) : l.remove(i);
                        l.sort();
                      }),
                    ),
                ]),
              ],
              if (r['freq'] == 'monthly')
                TextField(
                  controller: monthDay,
                  keyboardType: TextInputType.number,
                  decoration: InputDecoration(labelText: 'روز ماه (۱ تا ۳۱)'.tr),
                ),
              const SizedBox(height: 8),
              SegmentedButton<String>(
                showSelectedIcon: false,
                segments: [
                  ButtonSegment(value: 'calendar', label: Text('طبق تقویم'.tr)),
                  ButtonSegment(value: 'completion', label: Text('پس از انجام'.tr)),
                ],
                selected: {r['mode'] as String? ?? 'calendar'},
                onSelectionChanged: (s) => set(() => r['mode'] = s.first),
              ),
              Text(
                r['mode'] == 'completion'
                    ? 'نوبت بعد از روز انجام شمرده می‌شود.'.tr
                    : 'نوبت بعد طبق تقویم ساخته می‌شود، چه انجام شده باشد چه نه.'.tr,
                style: Theme.of(ctx).textTheme.bodySmall,
              ),
              const SizedBox(height: 8),
              Row(children: [
                Expanded(
                  child: ActionChip(
                    avatar: const Icon(Icons.event_busy, size: 16),
                    label: Text(r['until'] == null ? 'بدون تاریخ پایان'.tr : '${'تا'.tr} ${jDate(r['until'] as int)}'),
                    onPressed: () async {
                      final v = await pickDateTime(ctx, r['until'] as int?, withTime: false);
                      set(() => r['until'] = v);
                    },
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: TextField(
                    controller: count,
                    keyboardType: TextInputType.number,
                    decoration: InputDecoration(labelText: 'تعداد دفعات'.tr, isDense: true),
                  ),
                ),
              ]),
            ]),
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: Text('انصراف'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('ذخیره'.tr)),
        ],
      ),
    ),
  );
  if (ok != true) return null;
  int? asInt(TextEditingController c) => int.tryParse(L10n.latinDigits(c.text.trim()));
  r['every'] = (asInt(every) ?? 1).clamp(1, 365);
  r['count'] = asInt(count);
  if (r['freq'] == 'monthly') {
    r['month_day'] = (asInt(monthDay) ?? _jalaliDay(base)).clamp(1, 31);
  } else {
    r['month_day'] = null;
  }
  if (r['freq'] != 'weekly') r['weekdays'] = <int>[];
  return r;
}

int _jalaliDay(DateTime d) => Jalali.fromDateTime(d).day;

// ------------------------------------------------------------------ schedule: recurrence + reminders
const _offsets = [10, 30, 60, 180, 1440, 2880, 10080];

String offsetLabel(int m) {
  if (m % 10080 == 0) return '{0} هفته قبل'.trArgs([faDigits(m ~/ 10080)]);
  if (m % 1440 == 0) return '{0} روز قبل'.trArgs([faDigits(m ~/ 1440)]);
  if (m % 60 == 0) return '{0} ساعت قبل'.trArgs([faDigits(m ~/ 60)]);
  return '{0} دقیقه قبل'.trArgs([faDigits(m)]);
}

class ScheduleSection extends StatelessWidget {
  const ScheduleSection(this.t, {super.key});
  final Task t;

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final offs = t.remindOffsets;
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      sectionTitle(context, 'تکرار و یادآوری'.tr),
      Wrap(spacing: 6, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
        InputChip(
          avatar: const Icon(Icons.repeat, size: 18),
          label: Text(t.recurrence == null ? 'بدون تکرار'.tr : recurrenceLabel(t.recurrence)),
          onPressed: () async {
            final r = await editRecurrence(context, t.recurrence, t.dueAt);
            if (r != null) await state.saveTask(t..recurrence = r);
          },
          onDeleted: t.recurrence == null ? null : () => state.saveTask(t..recurrence = null),
        ),
        if (t.recurrence?['mode'] == 'completion') Chip(label: Text('پس از انجام'.tr)),
      ]),
      const SizedBox(height: 6),
      Wrap(spacing: 6, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
        const Icon(Icons.notifications_outlined, size: 18),
        ChoiceChip(
          label: Text('پیش‌فرض من'.tr),
          selected: offs == null,
          onSelected: (_) => state.saveTask(t..remindOffsets = null),
        ),
        for (final m in _offsets)
          FilterChip(
            label: Text(offsetLabel(m)),
            selected: offs?.contains(m) ?? false,
            onSelected: (v) {
              final l = [...?offs];
              v ? l.add(m) : l.remove(m);
              l.sort((a, b) => b - a);
              state.saveTask(t..remindOffsets = l);
            },
          ),
        InputChip(
          avatar: const Icon(Icons.alarm, size: 18),
          label: Text(t.remindAt == null ? 'یادآوری در زمان مشخص'.tr : jDate(t.remindAt, time: true)),
          onPressed: () async {
            final v = await pickDateTime(context, t.remindAt);
            if (v != null) await state.saveTask(t..remindAt = v);
          },
          onDeleted: t.remindAt == null ? null : () => state.saveTask(t..remindAt = null),
        ),
      ]),
      if (t.dueAt == null && (offs?.isNotEmpty ?? false))
        Text('یادآوری‌های «قبل از موعد» فقط وقتی موعد تعیین شده باشد کار می‌کنند.'.tr,
            style: Theme.of(context).textTheme.bodySmall),
    ]);
  }
}

// ------------------------------------------------------------------ dependencies
class DelayRiskBanner extends StatelessWidget {
  const DelayRiskBanner(this.t, {super.key});
  final Task t;
  @override
  Widget build(BuildContext context) {
    if (t.delayRisk == null) return const SizedBox.shrink();
    return Card(
      color: Colors.orange.withValues(alpha: 0.12),
      child: ListTile(
        leading: Icon(Icons.warning_amber, color: Colors.orange.shade800),
        title: Text('خطر تأخیر'.tr),
        subtitle: Text(
          'به‌خاطر تسکی که این تسک منتظر آن است، پایان پیش‌بینی‌شده {0} است{1}.'.trArgs([
            jDate(t.delayRisk),
            t.dueAt == null ? '' : ' (${'موعد'.tr}: ${dueLabel(t.dueAt)})',
          ]),
        ),
      ),
    );
  }
}

class DependenciesSection extends StatelessWidget {
  const DependenciesSection(this.t, {super.key});
  final Task t;

  Future<void> _add(BuildContext context, AppState state) async {
    final q = TextEditingController();
    final picked = await showDialog<String>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) {
          final s = q.text.trim().toLowerCase();
          final existing = state.links(t.id).map((l) => l.dependsOnId).toSet();
          final list = state
              .allTasks()
              .where((x) => x.id != t.id && !existing.contains(x.id) && isOpenTask(x))
              .where((x) => t.projectId == null || x.projectId == t.projectId || s.isNotEmpty)
              .where((x) => s.isEmpty || x.title.toLowerCase().contains(s))
              .take(50)
              .toList();
          return AlertDialog(
            title: Text('این تسک منتظر کدام تسک است؟'.tr),
            content: SizedBox(
              width: 480,
              height: 420,
              child: Column(children: [
                TextField(
                  controller: q,
                  autofocus: true,
                  decoration: InputDecoration(prefixIcon: const Icon(Icons.search), hintText: 'جستجو'.tr),
                  onChanged: (_) => set(() {}),
                ),
                Expanded(
                  child: ListView(children: [
                    for (final x in list)
                      ListTile(
                        dense: true,
                        title: Text(x.title),
                        subtitle: Text(
                          '${state.project(x.projectId)?.name ?? 'بدون پروژه'.tr}${x.dueAt == null ? '' : ' · ${dueLabel(x.dueAt)}'}',
                        ),
                        onTap: () => Navigator.pop(ctx, x.id),
                      ),
                  ]),
                ),
              ]),
            ),
          );
        },
      ),
    );
    if (picked != null) await state.addLink(t.id, picked);
  }

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final links = state.links(t.id);
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      sectionTitle(context, 'وابستگی‌ها'.tr, actions: [
        TextButton.icon(
          icon: const Icon(Icons.link),
          label: Text('منتظر تسک…'.tr),
          onPressed: () => _add(context, state),
        ),
      ]),
      if (links.isEmpty)
        Text('این تسک منتظر تسک دیگری نیست.'.tr, style: Theme.of(context).textTheme.bodySmall)
      else
        for (final l in links)
          Builder(builder: (context) {
            final d = state.task(l.dependsOnId);
            return ListTile(
              dense: true,
              contentPadding: EdgeInsets.zero,
              leading: Icon(
                d == null ? Icons.help_outline : taskStatusIcon(d.status),
                color: d == null ? null : taskStatusColor(context, d.status),
              ),
              title: Text(d?.title ?? l.dependsOnId),
              subtitle: Text([
                if (d?.dueAt != null) dueLabel(d!.dueAt),
                if (l.lagDays != 0) '{0} روز فاصله'.trArgs([faDigits(l.lagDays)]),
              ].join(' · ')),
              onTap: d == null ? null : () => openTask(context, d.id),
              trailing: IconButton(
                icon: const Icon(Icons.link_off),
                tooltip: 'حذف وابستگی'.tr,
                onPressed: () => state.removeLink(l.id),
              ),
            );
          }),
    ]);
  }
}

// ------------------------------------------------------------------ timer
class TimerSection extends StatefulWidget {
  const TimerSection(this.t, {super.key});
  final Task t;
  @override
  State<TimerSection> createState() => _TimerSectionState();
}

class _TimerSectionState extends State<TimerSection> {
  Future<Map<String, dynamic>>? server;

  @override
  void initState() {
    super.initState();
    _loadServer();
  }

  /// Optional enrichment: totals and AI tokens from the server (offline: ignored).
  void _loadServer() {
    final api = Provider.of<Api?>(context, listen: false);
    if (api == null || !api.loggedIn) return;
    server = api.get('/api/tasks/${widget.t.id}/time').catchError((_) => <String, dynamic>{});
  }

  Future<void> _manual(AppState state) async {
    final h = TextEditingController(), m = TextEditingController(), note = TextEditingController();
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('ثبت دستی زمان'.tr),
        content: SizedBox(
          width: 360,
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            Row(children: [
              Expanded(
                child: TextField(controller: h, keyboardType: TextInputType.number, decoration: InputDecoration(labelText: 'ساعت'.tr)),
              ),
              const SizedBox(width: 8),
              Expanded(
                child: TextField(controller: m, keyboardType: TextInputType.number, decoration: InputDecoration(labelText: 'دقیقه'.tr)),
              ),
            ]),
            TextField(controller: note, decoration: InputDecoration(labelText: 'یادداشت (اختیاری)'.tr)),
          ]),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: Text('انصراف'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('ثبت'.tr)),
        ],
      ),
    );
    if (ok != true) return;
    final sec = ((int.tryParse(L10n.latinDigits(h.text.trim())) ?? 0) * 60 + (int.tryParse(L10n.latinDigits(m.text.trim())) ?? 0)) * 60;
    if (sec <= 0) return;
    await state.addTimeEntry(widget.t.id, sec, note: note.text.trim().isEmpty ? null : note.text.trim());
  }

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final t = widget.t;
    final running = state.runningTimer();
    final mine = running?.taskId == t.id;
    final entries = state.timeEntries(t.id).where((e) => !e.running).toList();
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      sectionTitle(context, 'زمان صرف‌شده'.tr, actions: [
        TextButton.icon(icon: const Icon(Icons.more_time), label: Text('ثبت دستی'.tr), onPressed: () => _manual(state)),
      ]),
      Wrap(spacing: 8, runSpacing: 6, crossAxisAlignment: WrapCrossAlignment.center, children: [
        mine
            ? FilledButton.icon(
                style: FilledButton.styleFrom(backgroundColor: Colors.red),
                icon: const Icon(Icons.stop),
                label: Text('توقف'.tr),
                onPressed: () => stopTimerFlow(context, state),
              )
            : FilledButton.tonalIcon(
                icon: const Icon(Icons.play_arrow),
                label: Text('شروع زمان‌سنج'.tr),
                onPressed: () => state.startTimer(t),
              ),
        if (mine) const TimerAction(),
        Chip(avatar: const Icon(Icons.timelapse, size: 16), label: Text('{0} جمع'.trArgs([durationLabel(t.timeSpentSec)]))),
        if (t.estimateMin != null && t.estimateMin! > 0)
          Chip(
            label: Text('{0}٪ از تخمین'.trArgs([faDigits((t.timeSpentSec / 60 / t.estimateMin! * 100).round())])),
          ),
        if (server != null)
          FutureBuilder<Map<String, dynamic>>(
            future: server,
            builder: (_, s) {
              final tok = s.data?['tokens'] ?? s.data?['ai_tokens'];
              final n = tok is num ? tok.toInt() : (tok is Map ? ((tok['total'] as num?)?.toInt() ?? 0) : 0);
              if (n <= 0) return const SizedBox.shrink();
              return Chip(avatar: const Icon(Icons.token_outlined, size: 16), label: Text('{0} توکن هوش مصنوعی'.trArgs([faDigits(n)])));
            },
          ),
      ]),
      for (final e in entries.take(10))
        ListTile(
          dense: true,
          contentPadding: EdgeInsets.zero,
          leading: const Icon(Icons.schedule, size: 18),
          title: Text(durationLabel(e.seconds)),
          subtitle: Text('${jDate(e.startedAt, time: true)}${e.note == null ? '' : ' · ${e.note}'}'),
        ),
    ]);
  }
}

// ------------------------------------------------------------------ comments
class CommentsSection extends StatefulWidget {
  const CommentsSection(this.t, {super.key});
  final Task t;
  @override
  State<CommentsSection> createState() => _CommentsSectionState();
}

class _CommentsSectionState extends State<CommentsSection> {
  final c = TextEditingController();
  bool busy = false;

  @override
  void dispose() {
    c.dispose();
    super.dispose();
  }

  Future<void> _send(AppState state) async {
    final s = c.text.trim();
    if (s.isEmpty) return;
    c.clear();
    await state.addComment(widget.t.id, s);
  }

  Future<void> _attach(AppState state, String kind) async {
    final picker = AttachmentHooks.picker;
    if (picker == null) return;
    setState(() => busy = true);
    try {
      final id = await picker(context, widget.t.id, kind);
      if (id != null) await state.addComment(widget.t.id, c.text.trim(), kind: kind, attachmentId: id);
      c.clear();
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final list = state.comments(widget.t.id);
    final me = state.myPersonId;
    final hook = AttachmentHooks.picker != null;
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      sectionTitle(context, 'گفتگو'.tr, actions: [if (list.isNotEmpty) Text(faDigits(list.length))]),
      for (final m in list)
        Align(
          alignment: m.authorId != null && m.authorId == me ? AlignmentDirectional.centerStart : AlignmentDirectional.centerEnd,
          child: Container(
            constraints: const BoxConstraints(maxWidth: 520),
            margin: const EdgeInsets.symmetric(vertical: 3),
            padding: const EdgeInsets.all(10),
            decoration: BoxDecoration(
              color: m.authorId != null && m.authorId == me
                  ? Theme.of(context).colorScheme.primaryContainer
                  : Theme.of(context).colorScheme.surfaceContainerHighest,
              borderRadius: BorderRadius.circular(12),
            ),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('${m.authorName ?? ''} · ${relTime(m.createdAt)}', style: Theme.of(context).textTheme.bodySmall),
              if (m.kind != 'text')
                Row(mainAxisSize: MainAxisSize.min, children: [
                  Icon(m.kind == 'voice' ? Icons.mic : Icons.photo_outlined, size: 18),
                  const SizedBox(width: 4),
                  Text(m.kind == 'voice' ? 'ویس'.tr : 'عکس'.tr),
                ]),
              if ((m.body ?? '').isNotEmpty) SelectableText(m.body!),
            ]),
          ),
        ),
      Row(children: [
        Expanded(
          child: TextField(
            controller: c,
            minLines: 1,
            maxLines: 4,
            decoration: InputDecoration(hintText: 'نوشتن پیام…'.tr, isDense: true),
            onSubmitted: (_) => _send(state),
          ),
        ),
        if (busy) const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2)),
        if (hook) ...[
          IconButton(tooltip: 'ویس'.tr, icon: const Icon(Icons.mic_none), onPressed: busy ? null : () => _attach(state, 'voice')),
          IconButton(tooltip: 'عکس'.tr, icon: const Icon(Icons.photo_camera_outlined), onPressed: busy ? null : () => _attach(state, 'photo')),
        ],
        IconButton(tooltip: 'ارسال'.tr, icon: const Icon(Icons.send), onPressed: () => _send(state)),
      ]),
    ]);
  }
}

// ------------------------------------------------------------------ templates
Map<String, dynamic> templateBodyOf(AppState state, Task t) => {
  'title': t.title,
  'description': t.description,
  'priority': t.priority,
  'tags': t.tags.join(','),
  'checklist': [for (final c in t.checklist) {'t': c.t}],
  'subtasks': [
    for (final s in state.children(t.id))
      {
        'title': s.title,
        'offset_days': s.dueAt == null ? null : DateTime.fromMillisecondsSinceEpoch(s.dueAt!).difference(dayStart(DateTime.now())).inDays,
        'assignee_ids': s.assigneeIds,
      },
  ],
  'due_offset_days': t.dueAt == null ? null : DateTime.fromMillisecondsSinceEpoch(t.dueAt!).difference(dayStart(DateTime.now())).inDays,
  'remind_offsets': t.remindOffsets,
  'recurrence': t.recurrence,
  'assignee_ids': t.assigneeIds,
  'assign_mode': t.assignMode,
  'visibility': t.visibility,
};

Future<void> saveAsTemplate(BuildContext context, AppState state, Task t) async {
  final name = await promptText(context, 'نام قالب'.tr, initial: t.title);
  if (name == null || name.trim().isEmpty) return;
  await state.saveTemplate(TaskTemplate(id: newId(), projectId: t.projectId, name: name.trim(), body: templateBodyOf(state, t)));
  if (context.mounted) toast(context, 'قالب ذخیره شد'.tr);
}

/// Picks a template and creates its task(s); opens the new task.
Future<void> applyTemplateFlow(BuildContext context, AppState state, {String? projectId}) async {
  final list = state.templates().where((x) => projectId == null || x.projectId == null || x.projectId == projectId).toList();
  if (list.isEmpty) {
    toast(context, 'هنوز قالبی ذخیره نشده. از منوی یک تسک «ذخیره به‌عنوان قالب» را بزنید.'.tr);
    return;
  }
  final id = await showDialog<String>(
    context: context,
    builder: (ctx) => SimpleDialog(
      title: Text('ساخت تسک از قالب'.tr),
      children: [
        for (final x in list)
          SimpleDialogOption(
            onPressed: () => Navigator.pop(ctx, x.id),
            child: ListTile(
              leading: const Icon(Icons.copy_all_outlined),
              title: Text(x.name),
              subtitle: x.projectId == null ? null : Text(state.project(x.projectId)?.name ?? ''),
            ),
          ),
      ],
    ),
  );
  if (id == null) return;
  final ids = await state.applyTemplate(id, projectId: projectId);
  if (ids.isNotEmpty && context.mounted) openTask(context, ids.first);
}
