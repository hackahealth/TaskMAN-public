import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../models.dart';
import '../quick_add.dart';
import '../store.dart';
import '../store17.dart';
import '../l10n.dart';
import 'common.dart';
import 'task_meta.dart';

/// Short description of a recurrence map («هر ۲ هفته: شنبه، دوشنبه»).
String recurrenceLabel(Map<String, dynamic>? r) {
  if (r == null) return '';
  final every = (r['every'] as num?)?.toInt() ?? 1;
  final unit = switch (r['freq']) {
    'daily' => 'روز'.tr,
    'weekly' => 'هفته'.tr,
    'monthly' => 'ماه'.tr,
    _ => 'روز'.tr,
  };
  var s = every == 1 ? 'هر {0}'.trArgs([unit]) : 'هر {0} {1}'.trArgs([faDigits(every), unit]);
  final wd = ((r['weekdays'] as List?) ?? const []).map((e) => (e as num).toInt()).toList();
  if (r['freq'] == 'weekly' && wd.isNotEmpty) s += ': ${wd.map((i) => weekdayNames[i]).join('، ')}';
  if (r['freq'] == 'monthly' && r['month_day'] != null) s += ' · ${'روز {0}'.trArgs([faDigits(r['month_day'])])}';
  return s;
}

/// Saturday-first weekday names.
List<String> get weekdayNames => [
  'شنبه'.tr,
  'یکشنبه'.tr,
  'دوشنبه'.tr,
  'سه‌شنبه'.tr,
  'چهارشنبه'.tr,
  'پنجشنبه'.tr,
  'جمعه'.tr,
];

/// Creates a task from a quick-add result (offline: local write, synced later).
Future<Task?> createFromQuickAdd(AppState state, QuickAddResult r, {String? defaultProjectId}) async {
  if (r.title.isEmpty) return null;
  final pid = r.projectId ?? defaultProjectId;
  final t = await state.addTask(title: r.title, projectId: pid, priority: r.priority ?? 1, dueAt: r.dueAt);
  t
    ..kind = pid == null ? 'general' : 'project'
    ..visibility = pid == null && r.assigneeIds.length > 1 ? 'team' : 'private'
    ..starred = r.starred
    ..tags = r.tags
    ..recurrence = r.recurrence
    ..createdById = state.myPersonId;
  if (r.assigneeIds.isNotEmpty) {
    t
      ..assigneeIds = r.assigneeIds
      ..assignedById = state.myPersonId;
  }
  await state.saveTask(t);
  return t;
}

/// Text field at the top of the dashboard: type a line, see what was understood as chips, press enter.
class QuickAddBar extends StatefulWidget {
  const QuickAddBar({super.key, this.projectId});
  final String? projectId;
  @override
  State<QuickAddBar> createState() => _QuickAddBarState();
}

class _QuickAddBarState extends State<QuickAddBar> {
  final c = TextEditingController();
  QuickAddResult? r;

  void _parse(AppState state) {
    setState(() {
      r = c.text.trim().isEmpty
          ? null
          : parseQuickAdd(c.text, projects: state.projects, people: state.people(), meId: state.myPersonId);
    });
  }

  Future<void> _submit(AppState state) async {
    final res = parseQuickAdd(c.text, projects: state.projects, people: state.people(), meId: state.myPersonId);
    final t = await createFromQuickAdd(state, res, defaultProjectId: widget.projectId);
    if (t == null) return;
    c.clear();
    setState(() => r = null);
    if (mounted) toast(context, 'تسک «{0}» ساخته شد'.trArgs([t.title]));
  }

  @override
  void dispose() {
    c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final state = context.read<AppState>();
    final res = r;
    final people = {for (final p in state.people()) p.id: p.name};
    final chips = <Widget>[
      if (res != null) ...[
        if (res.dueAt != null) _chip(Icons.event, dueLabel(res.dueAt)),
        if (res.projectId != null) _chip(Icons.folder_outlined, state.project(res.projectId)?.name ?? ''),
        if (res.projectQuery != null) _chip(Icons.help_outline, '#${res.projectQuery}', warn: true),
        for (final id in res.assigneeIds) _chip(Icons.person_outline, people[id] ?? '#$id'),
        for (final u in res.unknownPeople) _chip(Icons.person_off_outlined, '@$u', warn: true),
        if (res.priority != null) _chip(Icons.flag_outlined, priorityLabels[res.priority]!),
        if (res.starred) _chip(Icons.star, 'مهم'.tr),
        for (final tag in res.tags) _chip(Icons.sell_outlined, tag),
        if (res.recurrence != null) _chip(Icons.repeat, recurrenceLabel(res.recurrence)),
      ],
    ];
    return Padding(
      padding: const EdgeInsets.fromLTRB(12, 8, 12, 4),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        TextField(
          key: const ValueKey('quick-add'),
          controller: c,
          textInputAction: TextInputAction.done,
          decoration: InputDecoration(
            isDense: true,
            prefixIcon: const Icon(Icons.add_task),
            hintText: 'تسک سریع: «تماس با پیمانکار فردا ساعت ۱۰ #کد @نام !فوری +برچسب»'.tr,
            border: const OutlineInputBorder(),
            suffixIcon: IconButton(
              tooltip: 'راهنما'.tr,
              icon: const Icon(Icons.help_outline),
              onPressed: () => showDialog(
                context: context,
                builder: (ctx) => AlertDialog(
                  title: Text('نشانه‌های تسک سریع'.tr),
                  content: SingleChildScrollView(
                    child: Text(
                      ('تاریخ: امروز، فردا، پس‌فردا، شنبه…جمعه، هفته بعد، ۱۵ آذر، ۱۴۰۳/۰۹/۱۵\n'
                              'ساعت: ساعت ۱۰، ۱۰:۳۰، صبح، عصر، شب\n'
                              'پروژه: #کد یا #نام_پروژه\n'
                              'شخص: @نام (یا @من)\n'
                              'اولویت: !فوری !بالا !عادی !کم یا !۳ تا !۰\n'
                              'مهم: *\n'
                              'برچسب: +برچسب\n'
                              'تکرار: هر روز، هر هفته، هر شنبه، هر ماه، هر ۲ روز').tr,
                    ),
                  ),
                ),
              ),
            ),
          ),
          onChanged: (_) => _parse(state),
          onSubmitted: (_) => _submit(state),
        ),
        if (chips.isNotEmpty)
          Padding(
            padding: const EdgeInsets.only(top: 6),
            child: Wrap(spacing: 6, runSpacing: 4, children: [
              if (res!.title.isNotEmpty) Text('«${res.title}»', style: Theme.of(context).textTheme.bodySmall),
              ...chips,
            ]),
          ),
      ]),
    );
  }

  Widget _chip(IconData icon, String label, {bool warn = false}) => Chip(
    visualDensity: VisualDensity.compact,
    materialTapTargetSize: MaterialTapTargetSize.shrinkWrap,
    avatar: Icon(icon, size: 16, color: warn ? Colors.orange.shade800 : null),
    label: Text(label),
    side: warn ? BorderSide(color: Colors.orange.shade800) : null,
  );
}
