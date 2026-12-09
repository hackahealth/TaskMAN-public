import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../models.dart';
import '../store.dart';
import 'common.dart';
import 'project_page.dart';
import 'task_page.dart';
import '../l10n.dart';

class SearchPage extends StatefulWidget {
  const SearchPage({super.key});
  @override
  State<SearchPage> createState() => _SearchPageState();
}

class _SearchPageState extends State<SearchPage> {
  String q = '';
  List<Memory> memories = [];

  Future<void> _search(AppState state, String v) async {
    setState(() => q = v.trim());
    if (q.isEmpty) return;
    final rows = await state.db.db.query('memories',
        where: 'deleted = 0 AND (content LIKE ? OR tags LIKE ?)', whereArgs: ['%$q%', '%$q%'], limit: 50);
    setState(() => memories = rows.map(Memory.fromMap).toList());
  }

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final words = q.split(RegExp(r'\s+')).where((w) => w.isNotEmpty).toList();
    bool hit(String? s) => s != null && words.every((w) => s.contains(w));
    final tasks = q.isEmpty ? <Task>[] : state.allTasks().where((t) => hit('${t.title} ${t.description ?? ''}')).take(100).toList();
    final projects = q.isEmpty ? [] : state.projects.where((p) => hit('${p.name} ${p.description ?? ''} ${p.brief ?? ''}')).toList();
    final contacts = q.isEmpty
        ? []
        : state.projects.expand((p) => state.contactsOf(p.id)).where((c) => hit('${c.name} ${c.phone} ${c.role ?? ''}')).toList();
    return Scaffold(
      appBar: AppBar(
        title: TextField(
          autofocus: true,
          decoration: InputDecoration(hintText: 'جستجو در پروژه‌ها، تسک‌ها، حافظه، مخاطبین…'.tr, border: InputBorder.none),
          onChanged: (v) => _search(state, v),
        ),
      ),
      body: q.isEmpty
          ? EmptyHint('چیزی بنویسید'.tr, icon: Icons.search)
          : ListView(children: [
              for (final p in projects)
                ListTile(
                  leading: const Icon(Icons.folder),
                  title: Text(p.name),
                  onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => ProjectPage(projectId: p.id))),
                ),
              for (final t in tasks)
                ListTile(
                  leading: Icon(t.isDone ? Icons.check_circle : Icons.radio_button_unchecked),
                  title: Text(t.title),
                  subtitle: Text(state.project(t.projectId)?.name ?? 'صندوق ورودی'.tr),
                  onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => TaskPage(taskId: t.id))),
                ),
              for (final m in memories)
                ListTile(
                  leading: const Icon(Icons.psychology_outlined),
                  title: Text(m.content, maxLines: 2, overflow: TextOverflow.ellipsis),
                  subtitle: Text(state.project(m.projectId)?.name ?? 'حافظهٔ سراسری'.tr),
                ),
              for (final c in contacts)
                ListTile(
                  leading: const Icon(Icons.person),
                  title: Text(c.name),
                  subtitle: Text('${c.phone} · ${state.project(c.projectId)?.name ?? ''}'),
                  onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => ProjectPage(projectId: c.projectId))),
                ),
              if (projects.isEmpty && tasks.isEmpty && memories.isEmpty && contacts.isEmpty) EmptyHint('چیزی پیدا نشد'.tr),
            ]),
    );
  }
}
