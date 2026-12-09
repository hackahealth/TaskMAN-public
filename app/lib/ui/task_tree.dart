import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../models.dart';
import '../store.dart';
import 'common.dart';
import 'task_form_sections.dart';
import 'task_meta.dart';
import 'task_page.dart';
import '../l10n.dart';

/// Cascading task tree with expand/collapse, quick status toggle and sub-task creation.
class TaskTree extends StatefulWidget {
  const TaskTree({super.key, required this.roots, this.showDone = false, this.reorderable = false});
  final List<Task> roots;
  final bool showDone;

  /// Drag handles to change the order of sibling tasks (sort_order).
  final bool reorderable;
  @override
  State<TaskTree> createState() => _TaskTreeState();
}

class _TaskTreeState extends State<TaskTree> {
  final Set<String> collapsed = {};

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final rows = <Widget>[];
    final flat = <Task>[];
    void walk(List<Task> tasks, int depth) {
      for (final t in tasks) {
        final kids = state.children(t.id);
        final visibleKids = widget.showDone ? kids : kids.where((k) => !k.isDone || state.children(k.id).isNotEmpty).toList();
        if (!widget.showDone && t.isDone && visibleKids.isEmpty) continue;
        final index = rows.length;
        flat.add(t);
        rows.add(_TaskRow(
          key: ValueKey('row-${t.id}'),
          dragHandle: !widget.reorderable
              ? null
              : kIsWeb
              ? ReorderableDragStartListener(index: index, child: const Icon(Icons.drag_indicator, size: 20))
              : ReorderableDelayedDragStartListener(index: index, child: const Icon(Icons.drag_indicator, size: 20)),
          task: t,
          depth: depth,
          childCount: kids.length,
          doneCount: kids.where((k) => k.isDone).length,
          collapsed: collapsed.contains(t.id),
          onToggle: () => setState(() => collapsed.contains(t.id) ? collapsed.remove(t.id) : collapsed.add(t.id)),
        ));
        if (!collapsed.contains(t.id)) walk(visibleKids, depth + 1);
      }
    }

    walk(widget.roots, 0);
    if (rows.isEmpty) return EmptyHint('تسکی نیست'.tr, icon: Icons.task_alt);
    if (!widget.reorderable) return ListView(padding: const EdgeInsets.only(bottom: 96), children: rows);
    return ReorderableListView(
      padding: const EdgeInsets.only(bottom: 96),
      buildDefaultDragHandles: false,
      onReorderItem: (from, to) => _reorder(state, flat, from, to),
      children: rows,
    );
  }

  /// A task only moves among its siblings: its new place is counted from the siblings shown above the drop point.
  /// Hidden siblings (done ones when they are not shown) keep their slots.
  Future<void> _reorder(AppState state, List<Task> flat, int from, int to) async {
    final moved = flat[from];
    final list = [...flat]..removeAt(from);
    list.insert(to, moved);
    final shown = list.where((t) => t.parentId == moved.parentId && t.projectId == moved.projectId).toList();
    final all = moved.parentId == null ? state.rootTasks(moved.projectId) : state.children(moved.parentId!);
    all.sort((a, b) => a.sortOrder != b.sortOrder ? a.sortOrder - b.sortOrder : a.createdAt - b.createdAt);
    final shownIds = shown.map((t) => t.id).toSet();
    var k = 0;
    final merged = [for (final t in all) shownIds.contains(t.id) ? shown[k++] : t];
    await state.reorder(merged);
  }
}

class _TaskRow extends StatelessWidget {
  const _TaskRow({
    super.key,
    this.dragHandle,
    required this.task,
    required this.depth,
    required this.childCount,
    required this.doneCount,
    required this.collapsed,
    required this.onToggle,
  });
  final Widget? dragHandle;
  final Task task;
  final int depth;
  final int childCount;
  final int doneCount;
  final bool collapsed;
  final VoidCallback onToggle;

  @override
  Widget build(BuildContext context) {
    final state = context.read<AppState>();
    final t = task;
    final overdue = t.dueAt != null && !t.isDone && t.dueAt! < DateTime.now().millisecondsSinceEpoch;
    return InkWell(
      onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => TaskPage(taskId: t.id))),
      onLongPress: () => taskMenu(context, state, t),
      child: Padding(
        padding: EdgeInsetsDirectional.only(start: 8.0 + depth * 22, end: 4, top: 2, bottom: 2),
        child: Row(children: [
          SizedBox(
            width: 28,
            child: childCount == 0
                ? null
                : IconButton(
                    padding: EdgeInsets.zero,
                    iconSize: 20,
                    icon: Icon(collapsed ? Icons.chevron_left : Icons.expand_more),
                    onPressed: onToggle,
                  ),
          ),
          Checkbox(
            value: t.isDone ? true : (t.status == 'doing' ? null : false),
            tristate: true,
            onChanged: (_) => state.setStatus(t, t.isDone ? 'todo' : 'done'),
          ),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(t.title,
                  style: TextStyle(
                    decoration: t.isDone ? TextDecoration.lineThrough : null,
                    color: t.isDone ? Theme.of(context).colorScheme.outline : null,
                    fontWeight: t.priority == 2 ? FontWeight.bold : null,
                  )),
              Wrap(spacing: 8, children: [
                if (t.source != 'manual')
                  Icon(sourceIcon(t.source), size: 14, color: Theme.of(context).colorScheme.outline),
                if (childCount > 0)
                  Text('${faDigits(doneCount)}/${faDigits(childCount)}', style: Theme.of(context).textTheme.bodySmall),
                if (t.dueAt != null)
                  Text(jDate(t.dueAt),
                      style: Theme.of(context).textTheme.bodySmall?.copyWith(color: overdue ? Colors.red : null)),
                if (t.assigneeName != null && t.status == 'doing')
                  Text('🤖 ${t.assigneeName}', style: Theme.of(context).textTheme.bodySmall),
              ]),
            ]),
          ),
          IconButton(
            tooltip: 'زیرتسک'.tr,
            icon: const Icon(Icons.add, size: 20),
            onPressed: () async {
              final title = await promptText(context, 'زیرتسک برای «{0}»'.trArgs([t.title]));
              if (title != null && title.trim().isNotEmpty) {
                await state.addTask(title: title.trim(), projectId: t.projectId, parentId: t.id);
              }
            },
          ),
          ?dragHandle,
        ]),
      ),
    );
  }
}

Future<void> taskMenu(BuildContext context, AppState state, Task t) async {
  final action = await showModalBottomSheet<String>(
    context: context,
    isScrollControlled: true,
    builder: (ctx) => SafeArea(
      child: SingleChildScrollView(child: Wrap(children: [
        ListTile(title: Text(t.title, maxLines: 1, overflow: TextOverflow.ellipsis)),
        for (final s in taskStatusLabels.entries)
          ListTile(
            leading: Icon(taskStatusIcon(s.key), color: taskStatusColor(context, s.key), size: 18),
            title: Text(s.value),
            onTap: () => Navigator.pop(ctx, 'status:${s.key}'),
          ),
        ListTile(leading: const Icon(Icons.drive_file_move_outline), title: Text('انتقال به پروژهٔ دیگر'.tr),
            onTap: () => Navigator.pop(ctx, 'move')),
        ListTile(leading: const Icon(Icons.bookmark_add_outlined), title: Text('ذخیره به‌عنوان قالب'.tr),
            onTap: () => Navigator.pop(ctx, 'template')),
        ListTile(leading: const Icon(Icons.copy_all_outlined), title: Text('ساخت تسک از قالب'.tr),
            onTap: () => Navigator.pop(ctx, 'apply')),
        ListTile(leading: const Icon(Icons.delete_outline), title: Text('حذف'.tr), onTap: () => Navigator.pop(ctx, 'delete')),
      ])),
    ),
  );
  if (action == null || !context.mounted) return;
  if (action.startsWith('status:')) {
    await changeStatus(context, state, t, action.substring(7));
  } else if (action == 'template') {
    await saveAsTemplate(context, state, t);
  } else if (action == 'apply') {
    await applyTemplateFlow(context, state, projectId: t.projectId);
  } else if (action == 'move') {
    final pid = await pickProject(context, state, allowInbox: true);
    if (pid != null) await state.moveTask(t, projectId: pid.isEmpty ? null : pid);
  } else if (action == 'delete') {
    if (await confirm(context, 'تسک «{0}» و همهٔ زیرتسک‌هایش حذف شود؟'.trArgs([t.title]))) await state.deleteTask(t);
  }
}
