import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../models.dart';
import '../api.dart';
import '../store.dart';
import '../store17.dart';
import '../sync.dart';
import '../task_logic.dart';
import '../l10n.dart';
import 'board_views.dart';
import 'common.dart';
import 'quick_add_bar.dart';
import 'task_meta.dart';
import 'timer_widgets.dart';

Map<String, (IconData, String)> get dashboardViews => {
  'list': (Icons.view_agenda_outlined, 'فهرست'.tr),
  'kanban': (Icons.view_kanban_outlined, 'کانبان'.tr),
  'eisenhower': (Icons.grid_view, 'ماتریس آیزنهاور'.tr),
  'calendar': (Icons.calendar_month_outlined, 'تقویم'.tr),
};

/// Home tab: my day, overdue, this week, important per project, general / delegated / review / blocked, workload
/// (admins), with filters, saved views, multi-select bulk actions and list / kanban / Eisenhower / calendar views.
class DashboardPage extends StatefulWidget {
  const DashboardPage({super.key, this.longPressDrag});

  /// Tests pass false to drag with a plain gesture.
  final bool? longPressDrag;
  @override
  State<DashboardPage> createState() => _DashboardPageState();
}

class _DashboardPageState extends State<DashboardPage> {
  String view = 'list';
  String scope = 'me'; // me | all (board views)
  TaskFilter filter = TaskFilter();
  Map<String, TaskFilter> saved = {};
  final Set<String> selected = {};
  final Set<String> collapsed = {};

  static const _kView = 'dash.view', _kScope = 'dash.scope', _kFilter = 'dash.filter', _kSaved = 'dash.saved_views';

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final p = await SharedPreferences.getInstance();
      final f = p.getString(_kFilter);
      final s = p.getString(_kSaved);
      if (!mounted) return;
      setState(() {
        view = dashboardViews.containsKey(p.getString(_kView)) ? p.getString(_kView)! : 'list';
        scope = p.getString(_kScope) == 'all' ? 'all' : 'me';
        if (f != null) filter = TaskFilter.fromJson(jsonDecode(f) as Map<String, dynamic>);
        if (s != null) {
          saved = {
            for (final e in (jsonDecode(s) as Map<String, dynamic>).entries)
              e.key: TaskFilter.fromJson(e.value as Map<String, dynamic>),
          };
        }
      });
    } catch (_) {}
  }

  Future<void> _persist() async {
    try {
      final p = await SharedPreferences.getInstance();
      await p.setString(_kView, view);
      await p.setString(_kScope, scope);
      await p.setString(_kFilter, jsonEncode(filter.toJson()));
      await p.setString(_kSaved, jsonEncode({for (final e in saved.entries) e.key: e.value.toJson()}));
    } catch (_) {}
  }

  void _setView(String v) {
    setState(() => view = v);
    _persist();
  }

  void _setFilter(TaskFilter f) {
    setState(() => filter = f);
    _persist();
  }

  List<Task> _f(List<Task> l) => filter.isEmpty ? l : l.where(filter.matches).toList();

  /// Tasks for the board views.
  List<Task> _boardTasks(AppState state) {
    final cutoff = DateTime.now().subtract(const Duration(days: 14)).millisecondsSinceEpoch;
    return state
        .queryTasks(
          projectId: filter.projectId,
          assignee: filter.assignee,
          priorityMin: filter.priorityMin,
          dueFrom: filter.dueFrom,
          dueTo: filter.dueTo,
          tag: filter.tag,
          status: filter.status,
        )
        .where((t) => scope == 'all' || isMine(t, state.myPersonId))
        .where((t) => isOpenTask(t) || (t.completedAt ?? t.updatedAt) >= cutoff)
        .toList();
  }

  void _toggle(String id) => setState(() => selected.contains(id) ? selected.remove(id) : selected.add(id));

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final wide = MediaQuery.sizeOf(context).width >= 700;
    final selecting = selected.isNotEmpty;
    return Scaffold(
      appBar: AppBar(
        title: selecting ? Text('{0} انتخاب‌شده'.trArgs([faDigits(selected.length)])) : Text('داشبورد'.tr),
        leading: selecting
            ? IconButton(icon: const Icon(Icons.close), onPressed: () => setState(selected.clear))
            : null,
        actions: [
          const TimerAction(),
          if (wide)
            SegmentedButton<String>(
              showSelectedIcon: false,
              segments: [
                for (final e in dashboardViews.entries)
                  ButtonSegment(value: e.key, icon: Icon(e.value.$1), tooltip: e.value.$2),
              ],
              selected: {view},
              onSelectionChanged: (s) => _setView(s.first),
            )
          else
            PopupMenuButton<String>(
              key: const ValueKey('view-menu'),
              tooltip: 'نما'.tr,
              icon: Icon(dashboardViews[view]!.$1),
              onSelected: _setView,
              itemBuilder: (_) => [
                for (final e in dashboardViews.entries)
                  PopupMenuItem(
                    value: e.key,
                    child: ListTile(leading: Icon(e.value.$1), title: Text(e.value.$2), dense: true),
                  ),
              ],
            ),
          IconButton(
            tooltip: 'فیلتر'.tr,
            icon: Badge(isLabelVisible: !filter.isEmpty, child: const Icon(Icons.filter_list)),
            onPressed: () => _editFilter(state),
          ),
          PopupMenuButton<String>(
            tooltip: 'نماهای ذخیره‌شده'.tr,
            icon: const Icon(Icons.bookmarks_outlined),
            onSelected: (v) async {
              if (v == '+') {
                final name = await promptText(context, 'نام این نما'.tr);
                if (name == null || name.trim().isEmpty) return;
                setState(() => saved[name.trim()] = filter.copy());
                _persist();
              } else if (v.startsWith('-')) {
                setState(() => saved.remove(v.substring(1)));
                _persist();
              } else if (saved[v] != null) {
                _setFilter(saved[v]!.copy());
              }
            },
            itemBuilder: (_) => [
              PopupMenuItem(value: '+', child: Text('ذخیرهٔ فیلتر فعلی به‌عنوان نما'.tr)),
              if (saved.isNotEmpty) const PopupMenuDivider(),
              for (final k in saved.keys)
                PopupMenuItem(
                  value: k,
                  child: Row(children: [
                    const Icon(Icons.bookmark_outline, size: 18),
                    const SizedBox(width: 8),
                    Expanded(child: Text(k)),
                    IconButton(
                      icon: const Icon(Icons.delete_outline, size: 18),
                      onPressed: () => Navigator.pop(context, '-$k'),
                    ),
                  ]),
                ),
            ],
          ),
        ],
      ),
      bottomNavigationBar: selecting ? _bulkBar(state) : null,
      body: Column(children: [
        const QuickAddBar(),
        if (!filter.isEmpty) _filterChips(state),
        if (view != 'list')
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 12),
            child: Row(children: [
              ChoiceChip(
                label: Text('کارهای من'.tr),
                selected: scope == 'me',
                onSelected: (_) {
                  setState(() => scope = 'me');
                  _persist();
                },
              ),
              const SizedBox(width: 6),
              ChoiceChip(
                label: Text('همه'.tr),
                selected: scope == 'all',
                onSelected: (_) {
                  setState(() => scope = 'all');
                  _persist();
                },
              ),
            ]),
          ),
        Expanded(
          child: switch (view) {
            'kanban' => KanbanView(tasks: _boardTasks(state), longPressDrag: widget.longPressDrag),
            'eisenhower' => EisenhowerView(tasks: _boardTasks(state), longPressDrag: widget.longPressDrag),
            'calendar' => CalendarView(tasks: _boardTasks(state), longPressDrag: widget.longPressDrag),
            _ => _list(state),
          },
        ),
      ]),
    );
  }

  // ------------------------------------------------------------ list view
  Widget _list(AppState state) {
    final today = _f(state.dashboardToday());
    final overdue = _f(state.dashboardOverdue());
    final week = _f(state.dashboardWeek());
    final important = {
      for (final e in state.importantByProject().entries)
        if (_f(e.value).isNotEmpty) e.key: _f(e.value),
    };
    final general = _f(state.generalTasks());
    final delegated = _f(state.delegatedByMe());
    final review = _f(state.reviewTasks());
    final blocked = _f(state.blockedTasks());
    final admin = state.identity?['is_admin'] == true;
    final sync = Provider.of<SyncService?>(context, listen: false);

    Widget stat(String label, int n, Color? color, String key) => ActionChip(
      avatar: CircleAvatar(
        backgroundColor: color ?? Theme.of(context).colorScheme.primary,
        child: Text(faDigits(n), style: const TextStyle(fontSize: 11, color: Colors.white)),
      ),
      label: Text(label),
      onPressed: () => setState(() => collapsed.remove(key)),
    );

    final children = <Widget>[
      Padding(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
        child: Wrap(spacing: 6, runSpacing: 4, children: [
          stat('امروز'.tr, today.length, null, 'today'),
          stat('عقب‌افتاده'.tr, overdue.length, overdue.isEmpty ? Colors.grey : Colors.red, 'overdue'),
          stat('این هفته'.tr, week.length, Colors.teal, 'week'),
          stat('منتظر بررسی'.tr, review.length, Colors.blue, 'review'),
          stat('مسدود'.tr, blocked.length, blocked.isEmpty ? Colors.grey : Colors.deepOrange, 'blocked'),
        ]),
      ),
      _section(state, 'today', 'امروز من'.tr, Icons.today, today, empty: 'برای امروز کاری ثبت نشده'.tr),
      _section(state, 'overdue', 'عقب‌افتاده'.tr, Icons.warning_amber, overdue, color: Colors.red),
      _section(state, 'week', 'این هفته'.tr, Icons.date_range, week),
      _header('important', 'مهم‌های هر پروژه'.tr, Icons.star_outline, important.values.fold(0, (a, l) => a + l.length)),
      if (!collapsed.contains('important'))
        for (final e in important.entries) ...[
          Padding(
            padding: const EdgeInsetsDirectional.only(start: 16, top: 6),
            child: Text(state.project(e.key)?.name ?? '', style: Theme.of(context).textTheme.labelLarge),
          ),
          for (final t in e.value) _card(t, showProject: false),
        ],
      _section(state, 'general', 'تسک‌های عمومی'.tr, Icons.public, general),
      _section(state, 'delegated', 'ارجاع‌داده‌شده توسط من'.tr, Icons.forward_to_inbox, delegated),
      _section(state, 'review', 'منتظر بررسی'.tr, Icons.fact_check_outlined, review),
      _section(state, 'blocked', 'مسدود'.tr, Icons.block, blocked, color: Colors.deepOrange),
      if (admin) ..._workload(state),
      const SizedBox(height: 96),
    ];
    return RefreshIndicator(
      onRefresh: () async {
        await sync?.sync();
      },
      child: LayoutBuilder(builder: (context, c) {
        final maxW = c.maxWidth > 1000 ? 1000.0 : c.maxWidth;
        return ListView(
          key: const ValueKey('dashboard-list'),
          physics: const AlwaysScrollableScrollPhysics(),
          padding: EdgeInsets.symmetric(horizontal: (c.maxWidth - maxW) / 2),
          children: children,
        );
      }),
    );
  }

  Widget _header(String key, String title, IconData icon, int count, {Color? color}) => InkWell(
    onTap: () => setState(() => collapsed.contains(key) ? collapsed.remove(key) : collapsed.add(key)),
    child: Padding(
      padding: const EdgeInsets.fromLTRB(12, 14, 12, 4),
      child: Row(children: [
        Icon(icon, size: 20, color: color ?? Theme.of(context).colorScheme.primary),
        const SizedBox(width: 8),
        Expanded(child: Text(title, style: Theme.of(context).textTheme.titleMedium)),
        Text(faDigits(count), key: ValueKey('count-$key'), style: Theme.of(context).textTheme.titleSmall),
        Icon(collapsed.contains(key) ? Icons.expand_more : Icons.expand_less),
      ]),
    ),
  );

  Widget _section(AppState state, String key, String title, IconData icon, List<Task> tasks, {Color? color, String? empty}) =>
      Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        _header(key, title, icon, tasks.length, color: color),
        if (!collapsed.contains(key)) ...[
          if (tasks.isEmpty && empty != null)
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 4),
              child: Text(empty, style: TextStyle(color: Theme.of(context).colorScheme.outline)),
            ),
          for (final t in tasks) _card(t),
        ],
      ]);

  Widget _card(Task t, {bool showProject = true}) => TaskCard(
    t,
    key: ValueKey('card-${t.id}'),
    selecting: selected.isNotEmpty,
    selected: selected.contains(t.id),
    onSelect: () => _toggle(t.id),
    showProject: showProject,
  );

  List<Widget> _workload(AppState state) {
    final open = state.allTasks().where(isOpenTask).toList();
    final rows = [
      for (final p in state.people())
        (
          p,
          open.where((t) => t.assigneeIds.contains(p.id)).length,
          open.where((t) => t.assigneeIds.contains(p.id) && isOverdue(t)).length,
        ),
    ]..sort((a, b) => b.$2 - a.$2);
    final maxOpen = rows.fold(1, (m, r) => r.$2 > m ? r.$2 : m);
    return [
      _header('workload', 'بار کاری هر نفر'.tr, Icons.groups_outlined, rows.length),
      if (!collapsed.contains('workload'))
        for (final r in rows)
          ListTile(
            dense: true,
            leading: CircleAvatar(child: Text(r.$1.initials.isEmpty ? '?' : r.$1.initials)),
            title: Text(r.$1.name),
            subtitle: LinearProgressIndicator(value: r.$2 / maxOpen),
            trailing: Text(
              '{0} باز · {1} عقب'.trArgs([faDigits(r.$2), faDigits(r.$3)]),
              style: TextStyle(color: r.$3 > 0 ? Colors.red : null),
            ),
            onTap: () => _setFilter(filter.copy()..assignee = r.$1.id),
          ),
    ];
  }

  // ------------------------------------------------------------ filters
  Widget _filterChips(AppState state) {
    final people = {for (final p in state.people()) p.id: p.name};
    final chips = <(String, VoidCallback)>[
      if (filter.projectId != null) (state.project(filter.projectId)?.name ?? '', () => filter.projectId = null),
      if (filter.assignee != null) ('👤 ${people[filter.assignee] ?? filter.assignee}', () => filter.assignee = null),
      if (filter.priorityMin != null)
        ('${'اولویت'.tr} ≥ ${priorityLabels[filter.priorityMin]}', () => filter.priorityMin = null),
      if (filter.tag != null) ('#${filter.tag}', () => filter.tag = null),
      if (filter.status != null) (taskStatusLabels[filter.status] ?? filter.status!, () => filter.status = null),
      if (filter.dueFrom != null || filter.dueTo != null)
        (
          '${jDate(filter.dueFrom)} – ${jDate(filter.dueTo)}',
          () => filter
            ..dueFrom = null
            ..dueTo = null,
        ),
    ];
    return SizedBox(
      height: 44,
      child: ListView(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.symmetric(horizontal: 12),
        children: [
          for (final c in chips)
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: 3),
              child: InputChip(
                label: Text(c.$1),
                onDeleted: () {
                  c.$2();
                  _setFilter(filter);
                },
              ),
            ),
          TextButton(onPressed: () => _setFilter(TaskFilter()), child: Text('پاک کردن فیلترها'.tr)),
        ],
      ),
    );
  }

  Future<void> _editFilter(AppState state) async {
    final f = filter.copy();
    final tags = {for (final t in state.allTasks()) ...t.tags}.toList()..sort();
    final people = state.people();
    final ok = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => SafeArea(
          child: Padding(
            padding: EdgeInsets.fromLTRB(16, 16, 16, 16 + MediaQuery.viewInsetsOf(ctx).bottom),
            child: SingleChildScrollView(
              child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                Text('فیلتر'.tr, style: Theme.of(ctx).textTheme.titleMedium),
                const SizedBox(height: 8),
                DropdownButtonFormField<String?>(
                  initialValue: f.projectId,
                  decoration: InputDecoration(labelText: 'پروژه'.tr),
                  items: [
                    DropdownMenuItem(value: null, child: Text('همه'.tr)),
                    for (final p in state.projects) DropdownMenuItem(value: p.id, child: Text(p.name)),
                  ],
                  onChanged: (v) => set(() => f.projectId = v),
                ),
                DropdownButtonFormField<int?>(
                  initialValue: people.any((p) => p.id == f.assignee) ? f.assignee : null,
                  decoration: InputDecoration(labelText: 'مسئول'.tr),
                  items: [
                    DropdownMenuItem(value: null, child: Text('همه'.tr)),
                    for (final p in people) DropdownMenuItem(value: p.id, child: Text(p.name)),
                  ],
                  onChanged: (v) => set(() => f.assignee = v),
                ),
                DropdownButtonFormField<int?>(
                  initialValue: f.priorityMin,
                  decoration: InputDecoration(labelText: 'حداقل اولویت'.tr),
                  items: [
                    DropdownMenuItem(value: null, child: Text('همه'.tr)),
                    for (final e in priorityLabels.entries) DropdownMenuItem(value: e.key, child: Text(e.value)),
                  ],
                  onChanged: (v) => set(() => f.priorityMin = v),
                ),
                DropdownButtonFormField<String?>(
                  initialValue: tags.contains(f.tag) ? f.tag : null,
                  decoration: InputDecoration(labelText: 'برچسب'.tr),
                  items: [
                    DropdownMenuItem(value: null, child: Text('همه'.tr)),
                    for (final t in tags) DropdownMenuItem(value: t, child: Text(t)),
                  ],
                  onChanged: (v) => set(() => f.tag = v),
                ),
                DropdownButtonFormField<String?>(
                  initialValue: f.status,
                  decoration: InputDecoration(labelText: 'وضعیت'.tr),
                  items: [
                    DropdownMenuItem(value: null, child: Text('همه'.tr)),
                    for (final e in taskStatusLabels.entries) DropdownMenuItem(value: e.key, child: Text(e.value)),
                  ],
                  onChanged: (v) => set(() => f.status = v),
                ),
                const SizedBox(height: 8),
                Wrap(spacing: 8, crossAxisAlignment: WrapCrossAlignment.center, children: [
                  Text('بازهٔ موعد:'.tr),
                  ActionChip(
                    label: Text(f.dueFrom == null ? 'از'.tr : jDate(f.dueFrom)),
                    onPressed: () async {
                      final v = await pickDateTime(ctx, f.dueFrom, withTime: false);
                      if (v != null) set(() => f.dueFrom = v);
                    },
                  ),
                  ActionChip(
                    label: Text(f.dueTo == null ? 'تا'.tr : jDate(f.dueTo)),
                    onPressed: () async {
                      final v = await pickDateTime(ctx, f.dueTo, withTime: false);
                      if (v != null) set(() => f.dueTo = DateTime.fromMillisecondsSinceEpoch(v).add(const Duration(hours: 23, minutes: 59)).millisecondsSinceEpoch);
                    },
                  ),
                  if (f.dueFrom != null || f.dueTo != null)
                    IconButton(
                      icon: const Icon(Icons.clear),
                      onPressed: () => set(() => f
                        ..dueFrom = null
                        ..dueTo = null),
                    ),
                ]),
                const SizedBox(height: 12),
                Row(children: [
                  TextButton(onPressed: () => set(() => f
                    ..projectId = null
                    ..assignee = null
                    ..priorityMin = null
                    ..tag = null
                    ..status = null
                    ..dueFrom = null
                    ..dueTo = null), child: Text('پاک کردن'.tr)),
                  const Spacer(),
                  FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('اعمال'.tr)),
                ]),
              ]),
            ),
          ),
        ),
      ),
    );
    if (ok == true) _setFilter(f);
  }

  // ------------------------------------------------------------ bulk actions
  Future<void> _bulkReview(String verdict, List<Task> tasks) async {
    if (tasks.length > 50) { toast(context, 'حداکثر ۵۰ تسک را برای بازبینی انتخاب کنید.'.tr); return; }
    String? note;
    if (verdict == 'reject') {
      note = await promptText(context, 'علت رد بازبینی'.tr);
      if (note == null || note.trim().isEmpty || !mounted) return;
    }
    try {
      final r = await context.read<Api>().tool('bulk_review_tasks', {'task_ids': tasks.map((t) => t.id).toList(), 'verdict': verdict, 'note': ?note});
      if (!mounted) return;
      final failures = (r['results'] as List? ?? []).whereType<Map>().where((r) => r['ok'] == false).toList();
      await showDialog<void>(context: context, builder: (ctx) => AlertDialog(title: Text('نتیجه بازبینی گروهی'.tr), content: SingleChildScrollView(child: Text(failures.isEmpty ? 'همه موارد بررسی شدند.'.tr : failures.map((r) => '${r['task_id']}: ${r['error']}').join('\n'))), actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: Text('بستن'.tr))]));
      if (!mounted) return;
      setState(selected.clear);
      await context.read<SyncService>().sync();
    } catch (e) { if (mounted) toast(context, '$e'); }
  }

  Widget _bulkBar(AppState state) {
    List<Task> sel() => [for (final id in selected) ?state.task(id)];
    return BottomAppBar(
      child: Row(children: [
        if (sel().isNotEmpty && sel().every((t) => t.status == 'review'))
          PopupMenuButton<String>(icon: const Icon(Icons.fact_check_outlined), tooltip: 'بازبینی گروهی'.tr,
            itemBuilder: (_) => [PopupMenuItem(value: 'approve', child: Text('تأیید'.tr)), PopupMenuItem(value: 'reject', child: Text('رد'.tr))],
            onSelected: (v) => _bulkReview(v, sel())),
        PopupMenuButton<String>(
          tooltip: 'تغییر وضعیت'.tr,
          icon: const Icon(Icons.published_with_changes),
          onSelected: (s) async {
            for (final t in sel()) {
              if (s == 'blocked') {
                if (!mounted) return;
                await changeStatus(context, state, t, s);
              } else {
                await state.setStatus(t, s);
              }
            }
            setState(selected.clear);
          },
          itemBuilder: (_) => [
            for (final e in taskStatusLabels.entries)
              if (!(e.key == 'done' && sel().any((t) => t.status == 'review'))) PopupMenuItem(value: e.key, child: Text(e.value)),
          ],
        ),
        IconButton(
          tooltip: 'تعیین مسئول'.tr,
          icon: const Icon(Icons.person_add_alt),
          onPressed: () async {
            final ids = await pickPeople(context, state.people(), const []);
            if (ids == null) return;
            for (final t in sel()) {
              await state.assign(t, ids);
            }
            setState(selected.clear);
          },
        ),
        IconButton(
          tooltip: 'تعیین موعد'.tr,
          icon: const Icon(Icons.event),
          onPressed: () async {
            final v = await pickDateTime(context, null);
            if (v == null) return;
            for (final t in sel()) {
              await state.saveTask(t..dueAt = v);
            }
            setState(selected.clear);
          },
        ),
        const Spacer(),
        TextButton(onPressed: () => setState(selected.clear), child: Text('لغو انتخاب'.tr)),
      ]),
    );
  }
}
