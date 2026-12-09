import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../store.dart';
import 'common.dart';
import 'knowledge_graph_page.dart';
import 'file_preview.dart';
import 'task_page.dart';
import '../l10n.dart';

class KnowledgePage extends StatefulWidget {
  const KnowledgePage(this.projectId, {super.key});
  final String projectId;
  @override
  State<KnowledgePage> createState() => _KnowledgePageState();
}

class _KnowledgePageState extends State<KnowledgePage> {
  Future<List<Map<String, dynamic>>>? data;
  int runOffset = 0, memoryOffset = 0;
  // 2.2: ask the memory (ranked recall) and clean duplicates
  final recallCtl = TextEditingController();
  List<dynamic>? recalled;
  bool recallHistory = false;

  Future<void> _recall() async {
    final q = recallCtl.text.trim();
    if (q.isEmpty) return;
    try {
      final r = await context.read<Api>().tool('recall', {
        'project_id': widget.projectId,
        'query': q,
        'limit': 12,
        'include_history': recallHistory,
      });
      if (mounted) setState(() => recalled = (r['memories'] ?? []) as List);
    } catch (e) {
      if (mounted) toast(context, '$e');
    }
  }

  Future<void> _consolidate() async {
    final api = context.read<Api>();
    final r = await api.tool('consolidate_memories', {'project_id': widget.projectId});
    if (!mounted) return;
    final n = (r['duplicates'] ?? 0) as int;
    if (n == 0) {
      toast(context, 'حافظهٔ تکراری پیدا نشد.'.tr);
      return;
    }
    final groups = (r['groups'] ?? []) as List;
    final go = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('{0} حافظهٔ تکراری'.trArgs([n])),
        content: SizedBox(
          width: 600,
          child: ListView(
            shrinkWrap: true,
            children: [
              for (final g in groups)
                ListTile(
                  leading: const Icon(Icons.check_circle_outline),
                  title: Text('${g['keep']['content']}'),
                  subtitle: Text('حذف {0} نسخهٔ تکراری'.trArgs([(g['remove'] as List).length])),
                ),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: Text('انصراف'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('حذف تکراری‌ها'.tr)),
        ],
      ),
    );
    if (go == true) {
      await api.tool('consolidate_memories', {'project_id': widget.projectId, 'apply': true});
      if (mounted) toast(context, 'تکراری‌ها حذف شدند؛ تاریخچه می‌ماند.'.tr);
    }
  }

  Widget _recallBox() => Card(
    child: Padding(
      padding: const EdgeInsets.all(8),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          TextField(
            controller: recallCtl,
            textInputAction: TextInputAction.search,
            onSubmitted: (_) => _recall(),
            decoration: InputDecoration(
              prefixIcon: const Icon(Icons.psychology_alt_outlined),
              labelText: 'از حافظهٔ پروژه بپرس'.tr,
              hintText: 'مثلاً: عمق فونداسیون چقدر تصویب شد؟'.tr,
              suffixIcon: IconButton(icon: const Icon(Icons.search), onPressed: _recall),
            ),
          ),
          Row(
            children: [
              Checkbox(
                value: recallHistory,
                onChanged: (v) => setState(() => recallHistory = v ?? false),
              ),
              Expanded(child: Text('حافظه‌های جایگزین‌شده و منقضی را هم نشان بده'.tr)),
              TextButton.icon(
                icon: const Icon(Icons.cleaning_services_outlined),
                label: Text('یافتن تکراری‌ها'.tr),
                onPressed: () => _action(_consolidate),
              ),
            ],
          ),
          if (recalled != null && recalled!.isEmpty)
            ListTile(title: Text('چیزی در حافظه پیدا نشد.'.tr)),
          for (final m in recalled ?? const [])
            ListTile(
              dense: true,
              leading: Icon(
                m['replaced_by'] != null
                    ? Icons.history
                    : (m['state'] == 'confirmed' ? Icons.verified_outlined : Icons.help_outline),
              ),
              title: Text('${m['content']}'),
              subtitle: Text([
                memoryKinds[m['kind']] ?? m['kind'],
                m['state'] == 'confirmed' ? 'تأییدشده'.tr : (m['state'] == 'proposed' ? 'پیشنهاد AI'.tr : '${m['state']}'),
                if (m['replaced_by'] != null) 'جایگزین شده'.tr,
                if (m['scope'] == 'global') 'سراسری'.tr,
                if (m['topic'] != null) '#${m['topic']}',
                '${m['updated'] ?? ''}',
              ].join(' · ')),
            ),
        ],
      ),
    ),
  );
  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() => setState(() {
    data = Future.wait([
      (context.read<AppState>().moduleAllowed('reports')
          ? context.read<Api>().tool('list_work_runs', {
              'project_id': widget.projectId,
              'offset': runOffset,
            })
          : Future.value(<String, dynamic>{'runs': []})),
      (context.read<AppState>().moduleAllowed('reports')
          ? context.read<Api>().tool('get_project_changes', {
              'project_id': widget.projectId,
            })
          : Future.value(<String, dynamic>{'events': []})),
      (context.read<AppState>().moduleAllowed('memories')
          ? context.read<Api>().tool('list_memories', {
              'project_id': widget.projectId,
              'limit': 100,
              'offset': memoryOffset,
            })
          : Future.value(<String, dynamic>{'memories': []})),
    ]);
  });
  Future<void> _action(Future<void> Function() f) async {
    try {
      await f();
      _load();
    } catch (e) {
      if (mounted) toast(context, '$e');
    }
  }

  Future<void> _newMemory() async {
    final api = context.read<Api>();
    List<dynamic> docs = [];
    try {
      docs =
          (await api.tool('list_documents', {
            'project_id': widget.projectId,
            'limit': 500,
          }))['documents'] ??
          [];
    } on ApiException {
      docs = [];
    }
    if (!mounted) return;
    final text = TextEditingController();
    String kind = 'note';
    String? source;
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text('ثبت در حافظه پروژه'.tr),
          content: SizedBox(
            width: 600,
            child: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  DropdownButtonFormField<String>(
                    initialValue: kind,
                    decoration: InputDecoration(labelText: 'نوع دانسته'.tr),
                    items: [
                      for (final e in memoryKinds.entries)
                        DropdownMenuItem(value: e.key, child: Text(e.value)),
                    ],
                    onChanged: (v) => set(() => kind = v!),
                  ),
                  TextField(
                    controller: text,
                    minLines: 3,
                    maxLines: 8,
                    decoration: InputDecoration(
                      labelText: 'محتوای مستقل و روشن'.tr,
                    ),
                  ),
                  DropdownButtonFormField<String>(
                    initialValue: source,
                    isExpanded: true,
                    decoration: InputDecoration(
                      labelText: 'سند مبنا (اختیاری)'.tr,
                    ),
                    items: [
                      DropdownMenuItem<String>(
                        value: null,
                        child: Text('بدون سند'.tr),
                      ),
                      for (final f in docs)
                        DropdownMenuItem(
                          value: f['id'] as String,
                          child: Text(
                            f['doc_title'] ?? f['path'],
                            overflow: TextOverflow.ellipsis,
                          ),
                        ),
                    ],
                    onChanged: (v) => set(() => source = v),
                  ),
                ],
              ),
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(ctx),
              child: Text('انصراف'.tr),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(ctx, true),
              child: Text('ثبت'.tr),
            ),
          ],
        ),
      ),
    );
    if (ok == true && text.text.trim().isNotEmpty) {
      final f = source == null
          ? null
          : docs.firstWhere((d) => d['id'] == source);
      await api.tool('remember', {
        'project_id': widget.projectId,
        'content': text.text,
        'kind': kind,
        if (f != null)
          'evidence': [
            {'file_id': f['id'], 'version': f['version_no']},
          ],
      });
    }
    text.dispose();
  }

  String _eventText(dynamic event) {
    try {
      final value = jsonDecode(event['details']);
      final input = value['input'] as Map?;
      if (input != null) {
        return [
          'result',
          'doing',
          'path',
          'changes',
          'remaining',
          'blockers',
        ].where(input.containsKey).map((k) => input[k]).join('\n');
      }
    } catch (_) {}
    return event['details'] ?? '';
  }

  @override
  Widget build(
    BuildContext context,
  ) => FutureBuilder<List<Map<String, dynamic>>>(
    future: data,
    builder: (_, s) {
      if (s.hasError) return EmptyHint('${s.error}');
      if (!s.hasData) return const Center(child: CircularProgressIndicator());
      final runs = (s.data![0]['runs'] ?? []) as List;
      final events = (s.data![1]['events'] ?? []) as List;
      final memories = (s.data![2]['memories'] ?? []) as List;
      return ListView(
        padding: const EdgeInsets.all(12),
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  'حافظه و تحویل کار'.tr,
                  style: Theme.of(context).textTheme.titleLarge,
                ),
              ),
              IconButton(icon: const Icon(Icons.refresh), onPressed: _load),
            ],
          ),
          TextButton.icon(
            icon: const Icon(Icons.account_tree_outlined),
            label: Text('گراف دانش و اعتبار حافظه'.tr),
            onPressed: () => Navigator.push(
              context,
              MaterialPageRoute(
                builder: (_) => KnowledgeGraphPage(projectId: widget.projectId),
              ),
            ),
          ),
          Text(
            'کار نیمه‌تمام، نتیجه مدل‌ها، تصمیم‌های معتبر و تغییرات اخیر در این بخش نگهداری می‌شوند.'
                .tr,
          ),
          if (context.read<AppState>().moduleAllowed('memories'))
            TextButton.icon(
              icon: const Icon(Icons.add),
              label: Text('ثبت دانسته یا تصمیم'.tr),
              onPressed: () => _action(_newMemory),
            ),
          if (context.read<AppState>().moduleAllowed('memories')) _recallBox(),
          TextButton.icon(
            icon: const Icon(Icons.manage_search),
            label: Text('به‌روزرسانی نمایه معنایی اسناد'.tr),
            onPressed: () => _action(() async {
              var more = true;
              while (more) {
                final r = await context.read<Api>().tool('reindex_knowledge', {
                  'project_id': widget.projectId,
                });
                more = r['more'] == true;
              }
              if (mounted) toast(this.context, 'نمایه اسناد به‌روز شد'.tr);
            }),
          ),
          Text(
            'تحویل کار و گزارش مدل‌ها'.tr,
            style: Theme.of(context).textTheme.titleMedium,
          ),
          OverflowBar(
            children: [
              if (runOffset > 0)
                TextButton(
                  onPressed: () {
                    runOffset = (runOffset - 30).clamp(0, runOffset);
                    _load();
                  },
                  child: Text('گزارش‌های جدیدتر'.tr),
                ),
              if (s.data![0]['has_more'] == true)
                TextButton(
                  onPressed: () {
                    runOffset += 30;
                    _load();
                  },
                  child: Text('گزارش‌های قدیمی‌تر'.tr),
                ),
            ],
          ),
          if (runs.isEmpty)
            ListTile(title: Text('هنوز گزارشی ثبت نشده است.'.tr)),
          for (final r in runs)
            Card(
              child: ExpansionTile(
                leading: Icon(
                  r['effective_status'] == 'completed'
                      ? Icons.task_alt
                      : Icons.pending_actions,
                ),
                title: Text(r['goal'] ?? ''),
                subtitle: Text(
                  '${r['agent']} · ${r['model'] ?? ''} · ${r['effective_status']}',
                ),
                children: [
                  ListTile(
                    title: SelectableText(
                      r['report'] ?? 'اجرا هنوز گزارش نهایی ندارد.'.tr,
                    ),
                  ),
                  if (r['task_id'] != null &&
                      context.read<AppState>().moduleAllowed('tasks'))
                    ListTile(
                      leading: const Icon(Icons.task_outlined),
                      title: Text('تسک مرتبط با گزارش'.tr),
                      onTap: () => Navigator.push(
                        context,
                        MaterialPageRoute(
                          builder: (_) => TaskPage(taskId: r['task_id']),
                        ),
                      ),
                    ),
                  for (final ref
                      in (jsonDecode(r['artifacts'] ?? '[]') as List))
                    ListTile(
                      leading: const Icon(Icons.link),
                      title: Text(ref['title'] ?? 'خروجی ثبت‌شده'.tr),
                      onTap: () => _action(() async {
                        if (ref['file_id'] != null) {
                          final doc = await context.read<Api>().tool(
                            'get_document',
                            {'file_id': ref['file_id']},
                          );
                          final file = Map<String, dynamic>.from(doc['file']);
                          if (ref['version'] != null) {
                            file['version_no'] = ref['version'];
                          }
                          if (mounted) await previewFile(this.context, file);
                        } else if (ref['task_id'] != null && mounted) {
                          await Navigator.push(
                            this.context,
                            MaterialPageRoute(
                              builder: (_) => TaskPage(taskId: ref['task_id']),
                            ),
                          );
                        }
                      }),
                    ),
                  if (r['remaining'] != null)
                    ListTile(
                      title: Text('باقی‌مانده'.tr),
                      subtitle: Text(r['remaining']),
                    ),
                  if (r['blockers'] != null)
                    ListTile(
                      title: Text('مانع'.tr),
                      subtitle: Text(r['blockers']),
                    ),
                  if (r['next_step'] != null)
                    ListTile(
                      title: Text('قدم بعدی'.tr),
                      subtitle: Text(r['next_step']),
                    ),
                  for (final e in (r['events'] ?? []) as List)
                    ListTile(
                      dense: true,
                      title: Text(
                        e['tool'] == 'checkpoint'
                            ? 'گزارش پیشرفت'.tr
                            : 'فعالیت ثبت‌شده'.tr,
                      ),
                      subtitle: SelectableText(_eventText(e)),
                    ),
                ],
              ),
            ),
          Text(
            'دانسته‌ها و تصمیم‌ها'.tr,
            style: Theme.of(context).textTheme.titleMedium,
          ),
          OverflowBar(
            children: [
              if (memoryOffset > 0)
                TextButton(
                  onPressed: () {
                    memoryOffset = (memoryOffset - 100).clamp(0, memoryOffset);
                    _load();
                  },
                  child: Text('حافظه‌های جدیدتر'.tr),
                ),
              if (s.data![2]['has_more'] == true)
                TextButton(
                  onPressed: () {
                    memoryOffset += 100;
                    _load();
                  },
                  child: Text('حافظه‌های قدیمی‌تر'.tr),
                ),
            ],
          ),
          for (final m in memories)
            Card(
              child: ExpansionTile(
                title: Text(m['content']),
                subtitle: Text(
                  '{0} · {1} · نسخه {2}'.trArgs([
                    m['state'] ?? 'confirmed',
                    m['author'],
                    m['version_no'] ?? 1,
                  ]) +
                      (m['replaced_by'] != null ? ' · ${'جایگزین شده'.tr}' : '') +
                      (m['topic'] != null ? ' · #${m['topic']}' : ''),
                ),
                children: [
                  if (m['evidence'] != null)
                    for (final ref in (jsonDecode(m['evidence']) as List))
                      ListTile(
                        leading: const Icon(Icons.link),
                        title: Text(
                          ref['file_id'] != null
                              ? 'سند مبنا · نسخه {0}'.trArgs([
                                  ref['version'] ?? "آخرین".tr,
                                ])
                              : 'تسک مبنا'.tr,
                        ),
                        onTap: ref['file_id'] == null
                            ? (ref['task_id'] != null &&
                                      context.read<AppState>().moduleAllowed(
                                        'tasks',
                                      )
                                  ? () => Navigator.push(
                                      context,
                                      MaterialPageRoute(
                                        builder: (_) =>
                                            TaskPage(taskId: ref['task_id']),
                                      ),
                                    )
                                  : null)
                            : () => _action(() async {
                                final doc = await context.read<Api>().tool(
                                  'get_document',
                                  {'file_id': ref['file_id']},
                                );
                                final file = Map<String, dynamic>.from(
                                  doc['file'],
                                );
                                if (ref['version'] != null) {
                                  file['version_no'] = ref['version'];
                                }
                                if (mounted) {
                                  await previewFile(this.context, file);
                                }
                              }),
                      ),
                  OverflowBar(
                    children: [
                      TextButton(
                        onPressed: () => _action(() async {
                          final api = this.context.read<Api>();
                          final text = await promptText(
                            this.context,
                            'ویرایش حافظه'.tr,
                            initial: m['content'],
                            maxLines: 8,
                          );
                          if (text != null) {
                            await api.tool('update_memory', {
                              'memory_id': m['id'],
                              'base_version': m['version_no'],
                              'content': text,
                            });
                          }
                        }),
                        child: Text('ویرایش'.tr),
                      ),
                      TextButton(
                        onPressed: () => _action(() async {
                          final api = this.context.read<Api>();
                          if (await confirm(
                            this.context,
                            'این حافظه حذف شود؟'.tr,
                          )) {
                            await api.tool('forget', {'memory_id': m['id']});
                          }
                        }),
                        child: Text('حذف'.tr),
                      ),
                      TextButton(
                        onPressed: () => _action(() async {
                          await context.read<Api>().tool('update_memory', {
                            'memory_id': m['id'],
                            'base_version': m['version_no'],
                            'state': 'confirmed',
                          });
                        }),
                        child: Text('تأیید دانسته'.tr),
                      ),
                      TextButton(
                        onPressed: () => _action(() async {
                          await context.read<Api>().tool('update_memory', {
                            'memory_id': m['id'],
                            'base_version': m['version_no'],
                            'state': 'disputed',
                          });
                        }),
                        child: Text('نیازمند بررسی'.tr),
                      ),
                      TextButton(
                        onPressed: () => _action(() async {
                          final h = await context.read<Api>().tool(
                            'memory_history',
                            {'memory_id': m['id']},
                          );
                          if (!mounted) return;
                          await showDialog<void>(
                            context: this.context,
                            builder: (ctx) => AlertDialog(
                              title: Text('نسخه‌های پیشین حافظه'.tr),
                              content: SizedBox(
                                width: 650,
                                child: SingleChildScrollView(
                                  child: Column(
                                    children: [
                                      for (final v in h['versions'])
                                        ListTile(
                                          title: SelectableText(
                                            (jsonDecode(v['snapshot'])
                                                    as Map)['content'] ??
                                                '',
                                          ),
                                          subtitle: Text(
                                            'نسخه {0} · {1}'.trArgs([
                                              v['version_no'],
                                              v['author'],
                                            ]),
                                          ),
                                        ),
                                    ],
                                  ),
                                ),
                              ),
                              actions: [
                                TextButton(
                                  onPressed: () => Navigator.pop(ctx),
                                  child: Text('بستن'.tr),
                                ),
                              ],
                            ),
                          );
                        }),
                        child: Text('تاریخچه کامل'.tr),
                      ),
                    ],
                  ),
                ],
              ),
            ),
          Row(
            children: [
              Expanded(
                child: Text(
                  'از آخرین حضور شما'.tr,
                  style: Theme.of(context).textTheme.titleMedium,
                ),
              ),
              TextButton(
                onPressed: () => _action(() async {
                  await context.read<Api>().tool('get_project_changes', {
                    'project_id': widget.projectId,
                    'acknowledge': true,
                  });
                }),
                child: Text('خواندم'.tr),
              ),
            ],
          ),
          for (final e in events)
            ListTile(
              leading: const Icon(Icons.history),
              title: Text('${e['actor']} · ${e['action']}'),
              subtitle: Text(e['details'] ?? ''),
            ),
        ],
      );
    },
  );
}
