import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:file_picker/file_picker.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../api.dart';
import '../models.dart';
import '../store.dart';
import '../store17.dart';
import 'common.dart';
import 'insights.dart';
import 'project_page.dart';
import 'portal_page.dart';
import 'signers_page.dart';
import 'v22_pages.dart';
import '../sync.dart';
import '../l10n.dart';

Map<String, String> get projectSorts => {
  'manual': 'ترتیب دستی'.tr,
  'name': 'نام'.tr,
  'newest': 'جدیدترین'.tr,
  'activity': 'آخرین فعالیت'.tr,
};

const folderColors = [0xFF2E6B5E, 0xFF1565C0, 0xFF6A1B9A, 0xFFC62828, 0xFFEF6C00, 0xFF558B2F, 0xFF5D4037, 0xFF455A64];

class ProjectsPage extends StatefulWidget {
  const ProjectsPage({super.key});
  @override
  State<ProjectsPage> createState() => _ProjectsPageState();
}

/// One row of the flat project list: a folder header (folder null = «بدون پوشه») or a project.
class _Entry {
  _Entry.header(this.folder) : project = null;
  _Entry.project(this.project, this.folder);
  final ProjectFolder? folder;
  final Project? project;
  bool get isHeader => project == null;
  String get key => isHeader ? 'h-${folder?.id ?? '-'}' : 'p-${project!.id}';
}

class _ProjectsPageState extends State<ProjectsPage> {
  bool showArchived = false;
  Map<String, int> tok = {};
  String sort = 'manual';
  Set<String> collapsed = {};

  @override
  void initState() {
    super.initState();
    _tokens();
    _prefs();
  }

  Future<void> _prefs() async {
    try {
      final p = await SharedPreferences.getInstance();
      if (!mounted) return;
      setState(() {
        final s = p.getString('projects.sort');
        if (projectSorts.containsKey(s)) sort = s!;
        collapsed = (p.getStringList('projects.collapsed') ?? const []).toSet();
      });
    } catch (_) {}
  }

  Future<void> _savePrefs() async {
    try {
      final p = await SharedPreferences.getInstance();
      await p.setString('projects.sort', sort);
      await p.setStringList('projects.collapsed', collapsed.toList());
    } catch (_) {}
  }

  /// Token totals per project come from the server (the models report them).
  Future<void> _tokens() async {
    try {
      final r = await context.read<Api>().tool('list_projects', {
        'include_archived': true,
      });
      final m = <String, int>{
        for (final p
            in ((r['projects'] ?? []) as List).cast<Map<String, dynamic>>())
          p['id'] as String: (p['tokens'] is num
              ? (p['tokens'] as num).toInt()
              : int.tryParse('${p['tokens'] ?? 0}') ?? 0),
      };
      if (mounted) setState(() => tok = m);
    } catch (_) {}
  }

  /// Projects of one folder in the chosen order (pinned first).
  List<Project> _sorted(AppState state, List<Project> list) {
    final last = <String, int>{};
    if (sort == 'activity') {
      for (final t in state.allTasks()) {
        final pid = t.projectId;
        if (pid != null && t.updatedAt > (last[pid] ?? 0)) last[pid] = t.updatedAt;
      }
    }
    int act(Project p) => (last[p.id] ?? 0) > p.updatedAt ? last[p.id]! : p.updatedAt;
    final out = [...list];
    out.sort((a, b) {
      if (a.pinned != b.pinned) return a.pinned ? -1 : 1;
      return switch (sort) {
        'name' => a.name.compareTo(b.name),
        'newest' => b.createdAt - a.createdAt,
        'activity' => act(b) - act(a),
        _ => a.sortOrder != b.sortOrder ? a.sortOrder - b.sortOrder : b.createdAt - a.createdAt,
      };
    });
    return out;
  }

  List<_Entry> _entries(AppState state) {
    final folders = state.folders();
    final ids = folders.map((f) => f.id).toSet();
    final all = state.orderedProjects();
    final out = <_Entry>[];
    final loose = _sorted(state, all.where((p) => p.folderId == null || !ids.contains(p.folderId)).toList());
    if (folders.isNotEmpty) out.add(_Entry.header(null));
    if (!collapsed.contains('-') || folders.isEmpty) out.addAll(loose.map((p) => _Entry.project(p, null)));
    for (final f in folders) {
      out.add(_Entry.header(f));
      if (collapsed.contains(f.id)) continue;
      out.addAll(_sorted(state, all.where((p) => p.folderId == f.id).toList()).map((p) => _Entry.project(p, f)));
    }
    return out;
  }

  Future<void> _onReorder(AppState state, List<_Entry> entries, int from, int to) async {
    final moved = entries[from];
    if (moved.isHeader) return;
    final list = [...entries]..removeAt(from);
    list.insert(to, moved);
    String? folder;
    final groups = <String?, List<Project>>{null: []};
    for (final e in list) {
      if (e.isHeader) {
        folder = e.folder?.id;
        groups.putIfAbsent(folder, () => []);
      } else {
        (groups[folder] ??= []).add(e.project!);
      }
    }
    final target = groups.entries.firstWhere((g) => g.value.contains(moved.project)).key;
    final source = moved.folder?.id;
    for (final g in {source, target}) {
      // Collapsed folders keep their hidden projects after the visible ones.
      final shown = groups[g] ?? [];
      final hidden = state.orderedProjects().where((p) => p.folderId == g && !shown.contains(p) && p != moved.project);
      await state.reorderProjects([...shown, ...hidden], folderId: g);
    }
  }

  Future<void> _editFolder(AppState state, ProjectFolder? f) async {
    final name = await promptText(context, f == null ? 'پوشهٔ جدید'.tr : 'تغییر نام پوشه'.tr, initial: f?.name ?? '');
    if (name == null || name.trim().isEmpty) return;
    if (f == null) {
      await state.saveFolder(ProjectFolder(id: newId(), name: name.trim(), sortOrder: state.folders().length));
    } else {
      await state.saveFolder(f..name = name.trim());
    }
  }

  Future<void> _folderColor(AppState state, ProjectFolder f) async {
    final c = await showDialog<int>(
      context: context,
      builder: (ctx) => SimpleDialog(
        title: Text('رنگ پوشه'.tr),
        children: [
          Padding(
            padding: const EdgeInsets.all(16),
            child: Wrap(spacing: 10, runSpacing: 10, children: [
              for (final c in folderColors)
                InkWell(
                  onTap: () => Navigator.pop(ctx, c),
                  child: CircleAvatar(
                    backgroundColor: Color(c),
                    radius: 18,
                    child: f.color == c ? const Icon(Icons.check, color: Colors.white) : null,
                  ),
                ),
            ]),
          ),
        ],
      ),
    );
    if (c != null) await state.saveFolder(f..color = c);
  }

  Future<void> _moveFolder(AppState state, ProjectFolder f, int dir) async {
    final list = state.folders();
    final i = list.indexOf(f), j = i + dir;
    if (j < 0 || j >= list.length) return;
    list.insert(j, list.removeAt(i));
    for (var k = 0; k < list.length; k++) {
      if (list[k].sortOrder != k) await state.saveFolder(list[k]..sortOrder = k);
    }
  }

  Future<void> _moveProject(AppState state, Project p) async {
    final folders = state.folders();
    final picked = await showDialog<String>(
      context: context,
      builder: (ctx) => SimpleDialog(
        title: Text('انتقال به پوشه'.tr),
        children: [
          SimpleDialogOption(
            onPressed: () => Navigator.pop(ctx, ''),
            child: ListTile(leading: const Icon(Icons.folder_off_outlined), title: Text('بدون پوشه'.tr)),
          ),
          for (final f in folders)
            SimpleDialogOption(
              onPressed: () => Navigator.pop(ctx, f.id),
              child: ListTile(leading: Icon(Icons.folder, color: f.color == null ? null : Color(f.color!)), title: Text(f.name)),
            ),
        ],
      ),
    );
    if (picked == null) return;
    final fid = picked.isEmpty ? null : picked;
    final group = state.orderedProjects().where((x) => x.folderId == fid && x != p).toList()..add(p);
    await state.reorderProjects(group, folderId: fid);
  }

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    return Scaffold(
      appBar: AppBar(
        title: Text(showArchived ? 'پروژه‌های بایگانی'.tr : 'پروژه‌ها'.tr),
        actions: [
          if (!showArchived) ...[
            PopupMenuButton<String>(
              tooltip: 'مرتب‌سازی'.tr,
              icon: const Icon(Icons.sort),
              initialValue: sort,
              onSelected: (v) {
                setState(() => sort = v);
                _savePrefs();
              },
              itemBuilder: (_) => [
                for (final e in projectSorts.entries)
                  CheckedPopupMenuItem(value: e.key, checked: sort == e.key, child: Text(e.value)),
              ],
            ),
            if (state.canCreateProject)
              IconButton(
                tooltip: 'پوشهٔ جدید'.tr,
                icon: const Icon(Icons.create_new_folder_outlined),
                onPressed: () => _editFolder(state, null),
              ),
          ],
          if (state.identity?['is_admin'] == true)
            IconButton(
              tooltip: 'بازیابی پشتیبان در پروژه جدید'.tr,
              icon: const Icon(Icons.restore),
              onPressed: () async {
                try {
                  final pick = await FilePicker.pickFiles(
                    type: FileType.custom,
                    allowedExtensions: ['zip'],
                  );
                  if (pick.isEmpty || !context.mounted) return;
                  final f = pick.single;
                  await context.read<Api>().restoreProjectBackup(
                    await f.readAsBytes(),
                    f.name,
                  );
                  if (!context.mounted) return;
                  await context.read<SyncService>().sync();
                  if (context.mounted) {
                    toast(context, 'پشتیبان در پروژه جدید بازیابی شد'.tr);
                  }
                } catch (e) {
                  if (context.mounted) toast(context, '$e');
                }
              },
            ),
          IconButton(
            tooltip: showArchived ? 'پروژه‌های فعال'.tr : 'بایگانی'.tr,
            icon: Icon(
              showArchived ? Icons.folder_open : Icons.archive_outlined,
            ),
            onPressed: () => setState(() => showArchived = !showArchived),
          ),
        ],
      ),
      floatingActionButton: !state.canCreateProject
          ? null
          : FloatingActionButton.extended(
              onPressed: () => editProject(context, state, null),
              icon: const Icon(Icons.add),
              label: Text('پروژهٔ جدید'.tr),
            ),
      body: LayoutBuilder(builder: (context, c) {
        final side = c.maxWidth > 1000 ? (c.maxWidth - 1000) / 2 : 0.0;
        final pad = EdgeInsets.fromLTRB(8 + side, 8, 8 + side, 96);
        if (showArchived) {
          final list = state.archivedProjects;
          if (list.isEmpty) return EmptyHint('پروژهٔ بایگانی‌شده‌ای نیست.'.tr, icon: Icons.archive_outlined);
          return ListView(padding: pad, children: [for (final p in list) _ProjectRow(p, tokens: tok[p.id] ?? 0)]);
        }
        if (state.projects.isEmpty && state.folders().isEmpty) {
          return EmptyHint('پروژه‌ای نیست. با دکمهٔ پایین پروژه بسازید.'.tr, icon: Icons.folder_off_outlined);
        }
        final entries = _entries(state);
        final manual = sort == 'manual';
        Widget row(int i) {
          final e = entries[i];
          if (e.isHeader) return _header(state, e.folder, key: ValueKey(e.key));
          return _ProjectRow(
            e.project!,
            key: ValueKey(e.key),
            tokens: tok[e.project!.id] ?? 0,
            dragHandle: !manual
                ? null
                : kIsWeb
                ? ReorderableDragStartListener(index: i, child: const Icon(Icons.drag_indicator))
                : ReorderableDelayedDragStartListener(index: i, child: const Icon(Icons.drag_indicator)),
            onMove: state.folders().isEmpty ? null : () => _moveProject(state, e.project!),
          );
        }

        if (!manual) {
          return ListView.builder(padding: pad, itemCount: entries.length, itemBuilder: (_, i) => row(i));
        }
        return ReorderableListView.builder(
          padding: pad,
          buildDefaultDragHandles: false,
          itemCount: entries.length,
          onReorderItem: (a, b) => _onReorder(state, entries, a, b),
          itemBuilder: (_, i) => row(i),
        );
      }),
    );
  }

  Widget _header(AppState state, ProjectFolder? f, {Key? key}) {
    final id = f?.id ?? '-';
    final open = !collapsed.contains(id);
    final folderIds = state.folders().map((x) => x.id).toSet();
    final count = state.projects
        .where((p) => f == null ? (p.folderId == null || !folderIds.contains(p.folderId)) : p.folderId == f.id)
        .length;
    return Material(
      key: key,
      color: Colors.transparent,
      child: ListTile(
        contentPadding: const EdgeInsetsDirectional.only(start: 8, end: 0),
        leading: Icon(open ? Icons.folder_open : Icons.folder, color: f?.color == null ? null : Color(f!.color!)),
        title: Text(f?.name ?? 'بدون پوشه'.tr, style: Theme.of(context).textTheme.titleSmall),
        subtitle: Text('{0} پروژه'.trArgs([faDigits(count)])),
        onTap: () {
          setState(() => open ? collapsed.add(id) : collapsed.remove(id));
          _savePrefs();
        },
        trailing: f == null || !state.canCreateProject
            ? Icon(open ? Icons.expand_less : Icons.expand_more)
            : PopupMenuButton<String>(
                onSelected: (v) async {
                  switch (v) {
                    case 'rename':
                      await _editFolder(state, f);
                    case 'color':
                      await _folderColor(state, f);
                    case 'up':
                      await _moveFolder(state, f, -1);
                    case 'down':
                      await _moveFolder(state, f, 1);
                    case 'delete':
                      if (await confirm(
                        context,
                        'پوشهٔ «{0}» حذف شود؟ پروژه‌هایش حذف نمی‌شوند و بدون پوشه می‌مانند.'.trArgs([f.name]),
                      )) {
                        await state.saveFolder(f..deleted = true);
                      }
                  }
                },
                itemBuilder: (_) => [
                  PopupMenuItem(value: 'rename', child: Text('تغییر نام'.tr)),
                  PopupMenuItem(value: 'color', child: Text('رنگ'.tr)),
                  PopupMenuItem(value: 'up', child: Text('بالاتر'.tr)),
                  PopupMenuItem(value: 'down', child: Text('پایین‌تر'.tr)),
                  PopupMenuItem(value: 'delete', child: Text('حذف پوشه'.tr)),
                ],
              ),
      ),
    );
  }
}

class _ProjectRow extends StatelessWidget {
  const _ProjectRow(this.p, {super.key, this.tokens = 0, this.dragHandle, this.onMove});
  final Project p;
  final int tokens;
  final Widget? dragHandle;
  final VoidCallback? onMove;
  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final pr = state.progress(p.id);
    final open = pr.total - pr.done;
    final small = Theme.of(context).textTheme.bodySmall;
    return Card(
      clipBehavior: Clip.antiAlias,
      margin: const EdgeInsetsDirectional.only(start: 16, end: 4, top: 3, bottom: 3),
      child: InkWell(
        onTap: () => Navigator.push(
          context,
          MaterialPageRoute(builder: (_) => ProjectPage(projectId: p.id)),
        ),
        child: Padding(
          padding: const EdgeInsetsDirectional.fromSTEB(12, 8, 4, 8),
          child: Row(children: [
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Row(children: [
                  if (p.pinned)
                    const Padding(padding: EdgeInsetsDirectional.only(end: 4), child: Icon(Icons.push_pin, size: 16)),
                  Expanded(
                    child: Text(
                      p.name,
                      style: Theme.of(context).textTheme.titleMedium,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                  Text(projectTypes[p.type] ?? p.type, style: small),
                ]),
                if ((p.description ?? '').isNotEmpty)
                  Text(
                    p.description!,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle(color: Theme.of(context).colorScheme.outline),
                  ),
                const SizedBox(height: 6),
                LinearProgressIndicator(value: pr.total == 0 ? 0 : pr.done / pr.total),
                const SizedBox(height: 4),
                Row(children: [
                  Expanded(
                    child: Text('{0} تسک باز از {1}'.trArgs([faDigits(open), faDigits(pr.total)]), style: small),
                  ),
                  if (tokens > 0) ...[
                    const Icon(Icons.token_outlined, size: 14),
                    const SizedBox(width: 2),
                    Text(tokensLabel(tokens), style: small),
                  ],
                ]),
              ]),
            ),
            PopupMenuButton<String>(
              onSelected: (v) async {
                if (v == 'pin') await state.saveProject(p..pinned = !p.pinned);
                if (v == 'move') onMove?.call();
              },
              itemBuilder: (_) => [
                PopupMenuItem(value: 'pin', child: Text(p.pinned ? 'برداشتن سنجاق'.tr : 'سنجاق به بالا'.tr)),
                if (onMove != null) PopupMenuItem(value: 'move', child: Text('انتقال به پوشه'.tr)),
              ],
            ),
            ?dragHandle,
          ]),
        ),
      ),
    );
  }
}

Future<void> editProject(
  BuildContext context,
  AppState state,
  Project? p,
) async {
  final name = TextEditingController(text: p?.name);
  final desc = TextEditingController(text: p?.description);
  var type = p?.type ?? 'general';
  var fileView = p?.fileView ?? 'auto';
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, set) => AlertDialog(
        title: Text(p == null ? 'پروژهٔ جدید'.tr : 'ویرایش پروژه'.tr),
        content: SizedBox(
          width: 480,
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextField(
                controller: name,
                autofocus: true,
                decoration: InputDecoration(labelText: 'نام پروژه'.tr),
              ),
              const SizedBox(height: 8),
              DropdownButtonFormField<String>(
                initialValue: fileView,
                decoration: InputDecoration(
                  labelText: 'اسناد پروژه چگونه پوشه‌بندی شوند؟'.tr,
                ),
                items: [
                  for (final e in {
                    'auto': 'خودکار؛ MDL در اولویت'.tr,
                    'mdl': 'MDL',
                    'category': 'نوع سند'.tr,
                    'path': 'پوشه‌های مسیر'.tr,
                    'daily': 'روزانه'.tr,
                    'monthly': 'ماهانه'.tr,
                    'yearly': 'سالانه'.tr,
                  }.entries)
                    DropdownMenuItem(value: e.key, child: Text(e.value)),
                ],
                onChanged: (v) => set(() => fileView = v!),
              ),
              TextField(
                controller: desc,
                maxLines: 3,
                minLines: 1,
                decoration: InputDecoration(labelText: 'توضیحات'.tr),
              ),
              const SizedBox(height: 8),
              DropdownButtonFormField<String>(
                initialValue: type,
                decoration: InputDecoration(labelText: 'نوع'.tr),
                items: [
                  for (final e in projectTypes.entries)
                    DropdownMenuItem(value: e.key, child: Text(e.value)),
                ],
                onChanged: (v) => set(() => type = v ?? type),
              ),
            ],
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx, false),
            child: Text('انصراف'.tr),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(ctx, true),
            child: Text('ذخیره'.tr),
          ),
        ],
      ),
    ),
  );
  if (ok != true || name.text.trim().isEmpty) return;
  if (p == null) {
    final np = await state.addProject(
      name.text.trim(),
      description: desc.text.trim(),
      type: type,
      fileView: fileView,
    );
    // Ask right away who prepares / checks / approves this project's documents (needs the project on the server).
    if (!context.mounted) return;
    final sync = context.read<SyncService>();
    try {
      await sync.pushNow();
    } catch (_) {
      return; // offline: the project page asks later
    }
    if (!context.mounted) return;
    // 2.2: parties first (client, consultant, contractor, own company, supervisor) from the company bank
    if (await confirm(context, 'ارکان پروژهٔ «{0}» (کارفرما، مشاور، پیمانکار، شرکت خودمان، ناظر) را الان از بانک شرکت‌ها تعیین می‌کنید؟'.trArgs([np.name])) &&
        context.mounted) {
      await Navigator.push(context, MaterialPageRoute(builder: (_) => ProjectPartiesPage(projectId: np.id, projectName: np.name)));
    }
    if (!context.mounted) return;
    final go = await confirm(
      context,
      'برای «{0}» تعیین کنید چه کسی (کدام مدل با نامی که داده‌اید، خودتان یا شخص دیگری) اسناد، نامه‌ها و ترنسمیتال‌ها را تهیه، کنترل و تأیید می‌کند؟'.trArgs([np.name]),
    );
    if (go && context.mounted) {
      await Navigator.push(
        context,
        MaterialPageRoute(builder: (_) => SignersPage(p: np)),
      );
    }
    if (!context.mounted || np.type != 'engineering') return;
    final portal = await confirm(
      context,
      'درگاه کارفرما برای «{0}»: کدهای بررسی کارفرما/مشاور، نام و لوگوی شرکت، تلفن و ایمیل را الان تعیین می‌کنید؟'.trArgs([np.name]),
    );
    if (portal && context.mounted) {
      await Navigator.push(
        context,
        MaterialPageRoute(builder: (_) => ClientPortalPage(p: np)),
      );
    }
  } else {
    p.fileView = fileView;
    p
      ..name = name.text.trim()
      ..description = desc.text.trim()
      ..type = type;
    await state.saveProject(p);
  }
}
