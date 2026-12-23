import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../models.dart';
import '../store.dart';
import '../sync.dart';
import 'common.dart';
import 'upgrade16_pages.dart';
import 'ai_widgets.dart';
import 'contacts_picker.dart';
import 'files_tab.dart';
import 'mdl_tab.dart';
import 'profile_page.dart';
import 'contracts_page.dart';
import 'proposals_page.dart';
import 'workflow_policy_page.dart';
import 'projects_page.dart';
import 'quick_add_bar.dart';
import 'task_form_sections.dart';
import 'task_tree.dart';
import 'knowledge_page.dart';
import '../voice.dart';
import '../save_file.dart';
import '../l10n.dart';
import 'v22_pages.dart';

class ProjectPage extends StatefulWidget {
  const ProjectPage({super.key, required this.projectId});
  final String projectId;
  @override
  State<ProjectPage> createState() => _ProjectPageState();
}

class _ProjectPageState extends State<ProjectPage> {
  bool showDone = false;

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final p = state.project(widget.projectId);
    if (p == null) return Scaffold(body: EmptyHint('پروژه پیدا نشد'.tr));
    final labels = [
      'نمای کلی'.tr,
      'تسک‌ها'.tr,
      'فایل‌ها و نامه‌ها'.tr,
      'MDL / MDR',
      'خلاصه'.tr,
      'شناسنامه'.tr,
      'حافظه و تحویل کار'.tr,
      'مخاطبین'.tr,
      'هیستوری'.tr,
    ];
    const modules = [
      'projects',
      'tasks',
      'documents',
      'documents',
      'projects',
      'projects',
      'knowledge',
      'contacts',
      'reports',
    ];
    final allowed = [
      for (var i = 0; i < modules.length; i++)
        if (state.moduleAllowed(modules[i]) ||
            (modules[i] == 'knowledge' &&
                (state.moduleAllowed('memories') ||
                    state.moduleAllowed('reports'))))
          i,
    ];
    if (allowed.isEmpty) {
      return Scaffold(
        body: EmptyHint('ماژولی از این پروژه برای شما فعال نیست.'.tr),
      );
    }
    return DefaultTabController(
      length: allowed.length,
      child: Scaffold(
        appBar: AppBar(
          title: Text(p.name),
          actions: [
            if (state.canManageProject(p.id) && state.moduleAllowed('ai'))
              IconButton(icon: const Icon(Icons.policy_outlined), tooltip: 'مجوز پیش‌فرض هوش مصنوعی'.tr,
                onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => WorkflowPolicyPage(projectId: p.id)))),
            if (state.moduleAllowed('contracts'))
              IconButton(icon: const Icon(Icons.handshake_outlined), tooltip: 'قراردادها'.tr,
                onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => ContractsPage(projectId: p.id, canEdit: state.canEditProject)))),
            if (state.moduleAllowed('documents'))
              PopupMenuButton<String>(
                icon: const Icon(Icons.fact_check_outlined),
                tooltip: 'استاندارد، صدور و ساخت سند'.tr,
                onSelected: (v) => Navigator.push(
                  context,
                  MaterialPageRoute(
                    builder: (_) => switch (v) {
                      'proposals' => ProposalsPage(projectId: p.id, canEdit: state.canEditProject(p.id)),
                      'standards' => StandardsPage(projectId: p.id, canEdit: state.canManageProject(p.id)),
                      'issues' => IssuesPage(projectId: p.id, canDecide: state.canManageProject(p.id)),
                      _ => ComposePage(projectId: p.id),
                    },
                  ),
                ),
                itemBuilder: (_) => [
                  PopupMenuItem(value: 'proposals', child: Text('پیشنهادات مالی'.tr)),
                  PopupMenuItem(value: 'standards', child: Text('استاندارد اسناد پروژه'.tr)),
                  PopupMenuItem(value: 'issues', child: Text('صدور اسناد'.tr)),
                  if (state.canEditProject(p.id)) PopupMenuItem(value: 'compose', child: Text('ساخت نامه و سند'.tr)),
                ],
              ),
            if (state.canManageProject(p.id) && state.moduleAllowed('projects'))
              PopupMenuButton<String>(
                onSelected: (v) async {
                  switch (v) {
                    case 'backup':
                      try {
                        final bytes = await context.read<Api>().download(
                          '/api/projects/${p.id}/backup',
                        );
                        await saveBytes(bytes, 'TaskMAN-${p.id}.zip');
                      } catch (e) {
                        if (context.mounted) toast(context, '$e');
                      }
                    case 'edit':
                      await editProject(context, state, p);
                    case 'parties':
                      await Navigator.push(context, MaterialPageRoute(builder: (_) => ProjectPartiesPage(projectId: p.id, projectName: p.name)));
                    case 'archive':
                      p.status = p.status == 'archived' ? 'active' : 'archived';
                      await state.saveProject(
                        p,
                        action: p.status == 'archived'
                            ? 'project_archived'
                            : 'project_updated',
                      );
                    case 'delete':
                      if (await confirm(
                        context,
                        'پروژهٔ «{0}» با همهٔ تسک‌ها حذف شود؟'.trArgs([p.name]),
                      )) {
                        await state.deleteProject(p);
                        if (context.mounted) Navigator.pop(context);
                      }
                  }
                },
                itemBuilder: (_) => [
                  if (state.identity?['is_admin'] == true)
                    PopupMenuItem(
                      value: 'backup',
                      child: Text('پشتیبان کامل پروژه'.tr),
                    ),
                  PopupMenuItem(value: 'edit', child: Text('ویرایش'.tr)),
                  PopupMenuItem(value: 'parties', child: Text('ارکان پروژه'.tr)),
                  PopupMenuItem(
                    value: 'archive',
                    child: Text(
                      p.status == 'archived' ? 'خروج از بایگانی'.tr : 'بایگانی'.tr,
                    ),
                  ),
                  PopupMenuItem(value: 'delete', child: Text('حذف'.tr)),
                ],
              ),
          ],
          bottom: TabBar(
            isScrollable: true,
            tabAlignment: TabAlignment.start,
            tabs: [for (final i in allowed) Tab(text: labels[i])],
          ),
        ),
        body: TabBarView(
          children:
              <Widget>[
                    Builder(
                      builder: (ctx) => ProjectOverviewTab(
                        p,
                        onOpenTab: (i) {
                          if (allowed.contains(i)) {
                            DefaultTabController.of(ctx)
                                .animateTo(allowed.indexOf(i));
                          }
                        },
                      ),
                    ),
                    Column(
                      children: [
                        if (state.canEditProject(p.id)) QuickAddBar(projectId: p.id),
                        Row(
                          children: [
                            Expanded(
                              child: SwitchListTile(
                                dense: true,
                                title: Text('نمایش انجام‌شده‌ها'.tr),
                                value: showDone,
                                onChanged: (v) => setState(() => showDone = v),
                              ),
                            ),
                            if (state.canEditProject(p.id))
                              TextButton.icon(
                                icon: const Icon(Icons.copy_all_outlined),
                                label: Text('از قالب'.tr),
                                onPressed: () => applyTemplateFlow(context, state, projectId: p.id),
                              ),
                          ],
                        ),
                        Expanded(
                          child: TaskTree(
                            roots: state.rootTasks(p.id),
                            showDone: showDone,
                            reorderable: state.canEditProject(p.id),
                          ),
                        ),
                      ],
                    ),
                    FilesTab(p),
                    MdlTab(p),
                    _BriefTab(p),
                    ProfileTab(p),
                    KnowledgePage(p.id),
                    _ContactsTab(p),
                    _HistoryTab(p.id),
                  ].indexed
                  .where((e) => allowed.contains(e.$1))
                  .map((e) => e.$2)
                  .toList(),
        ),
        // Only on the tasks tab: the other tabs have their own button (they used to overlap).
        floatingActionButton: Builder(
          builder: (ctx) {
            final tc = DefaultTabController.of(ctx);
            return AnimatedBuilder(
              animation: tc,
              builder: (_, _) =>
                  tc.index != allowed.indexOf(1) ||
                      tc.indexIsChanging ||
                      !state.canEditProject(p.id)
                  ? const SizedBox.shrink()
                  : Column(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        FloatingActionButton.small(
                          heroTag: 'voice-task',
                          tooltip: 'ویس → تسک'.tr,
                          onPressed: () =>
                              addVoiceNote(ctx, state, projectId: p.id),
                          child: const Icon(Icons.mic),
                        ),
                        const SizedBox(height: 10),
                        FloatingActionButton(
                          heroTag: 'task',
                          tooltip: 'تسک جدید'.tr,
                          onPressed: () async {
                            final title = await promptText(
                              ctx,
                              'تسک جدید در {0}'.trArgs([p.name]),
                            );
                            if (title != null && title.trim().isNotEmpty) {
                              await state.addTask(
                                title: title.trim(),
                                projectId: p.id,
                              );
                            }
                          },
                          child: const Icon(Icons.add_task),
                        ),
                      ],
                    ),
            );
          },
        ),
      ),
    );
  }
}

// ---------------- history (50 per page) ----------------
class _HistoryTab extends StatefulWidget {
  const _HistoryTab(this.projectId);
  final String projectId;
  @override
  State<_HistoryTab> createState() => _HistoryTabState();
}

class _HistoryTabState extends State<_HistoryTab> {
  int limit = AppState.pageSize;

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    return FutureBuilder(
      future: state.historyOfProject(widget.projectId, limit: limit + 1),
      builder: (_, s) {
        if (!s.hasData) return const Center(child: CircularProgressIndicator());
        final all = s.data!;
        final more = all.length > limit;
        return HistoryList(
          more ? all.sublist(0, limit) : all,
          onMore: more
              ? () => setState(() => limit += AppState.pageSize)
              : null,
        );
      },
    );
  }
}

// ---------------- brief ----------------
class _BriefTab extends StatelessWidget {
  const _BriefTab(this.p);
  final Project p;

  @override
  Widget build(BuildContext context) {
    final api = context.read<Api>();
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        Row(
          children: [
            Expanded(
              child: Text(
                p.brief == null
                    ? 'هنوز خلاصه‌ای نوشته نشده.'.tr
                    : 'آخرین به‌روزرسانی: {0} · {1}'.trArgs([p.briefAuthor ?? '', jDate(p.briefUpdatedAt, time: true)]),
                style: Theme.of(context).textTheme.bodySmall,
              ),
            ),
            TextButton.icon(
              icon: const Icon(Icons.history),
              label: Text('نسخه‌ها'.tr),
              onPressed: () async {
                try {
                  final r = await api.get(
                    '/api/projects/${p.id}/brief/versions',
                  );
                  if (!context.mounted) return;
                  final versions = (r['versions'] as List)
                      .cast<Map<String, dynamic>>();
                  await showDialog(
                    context: context,
                    builder: (_) => AlertDialog(
                      title: Text('نسخه‌های خلاصه'.tr),
                      content: SizedBox(
                        width: 600,
                        child: ListView(
                          shrinkWrap: true,
                          children: [
                            for (final v in versions)
                              ExpansionTile(
                                title: Text(
                                  '${v['author']} · ${jDate((v['created_at'] as num).toInt(), time: true)}',
                                ),
                                children: [
                                  Padding(
                                    padding: const EdgeInsets.all(8),
                                    child: SelectableText(v['brief'] as String),
                                  ),
                                ],
                              ),
                          ],
                        ),
                      ),
                    ),
                  );
                } on ApiException catch (e) {
                  if (context.mounted) toast(context, e.message);
                }
              },
            ),
            TextButton.icon(
              icon: const Icon(Icons.edit),
              label: Text('ویرایش'.tr),
              onPressed: () async {
                final text = await promptText(
                  context,
                  'خلاصهٔ پروژه'.tr,
                  initial: p.brief ?? '',
                  maxLines: 16,
                );
                if (text == null || text.trim().isEmpty) return;
                try {
                  await api.tool('update_project_brief', {
                    'project_id': p.id,
                    'brief': text.trim(),
                  });
                  if (context.mounted) await context.read<SyncService>().sync();
                } on ApiException catch (e) {
                  if (context.mounted) {
                    toast(
                      context,
                      'برای ویرایش خلاصه اتصال به سرور لازم است: {0}'.trArgs([e.message]),
                    );
                  }
                }
              },
            ),
          ],
        ),
        const Divider(),
        SelectableText(
          p.brief ??
              ('خلاصهٔ پروژه را هوش مصنوعی‌ها (یا خودتان) می‌نویسند و هر مدلی قبل از کار اول آن را می‌خواند.\n' 'از هر مدل متصل بخواهید: «خلاصهٔ این پروژه رو به‌روز کن».').tr,
        ),
      ],
    );
  }
}

// ---------------- contacts ----------------
class _ContactsTab extends StatelessWidget {
  const _ContactsTab(this.p);
  final Project p;

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final list = state.contactsOf(p.id);
    return Scaffold(
      floatingActionButton: FloatingActionButton.small(
        heroTag: 'contact',
        tooltip: 'افزودن شماره'.tr,
        onPressed: () => addContactFlow(context, state, p.id),
        child: const Icon(Icons.person_add_alt),
      ),
      body: list.isEmpty
          ? EmptyHint(
              'شماره‌های این پروژه را اضافه کنید تا تماس‌ها و پیامک‌هایشان خودکار در این پروژه ثبت شود.'.tr,
              icon: Icons.contact_phone_outlined,
            )
          : ListView(
              children: [
                for (final c in list)
                  ListTile(
                    leading: const Icon(Icons.person),
                    title: Text(c.name),
                    subtitle: Text(
                      '${c.phone}${c.role == null || c.role!.isEmpty ? '' : ' · ${c.role}'}',
                      textDirection: TextDirection.ltr,
                      textAlign: TextAlign.right,
                    ),
                    trailing: IconButton(
                      icon: const Icon(Icons.delete_outline),
                      onPressed: () async {
                        if (await confirm(context, '{0} حذف شود؟'.trArgs([c.name]))) {
                          await state.deleteContact(c);
                        }
                      },
                    ),
                    onLongPress: () =>
                        Clipboard.setData(ClipboardData(text: c.phone)),
                  ),
              ],
            ),
    );
  }
}

Future<void> addContactFlow(
  BuildContext context,
  AppState state,
  String projectId, {
  String? phone,
}) async {
  final picked = phone == null ? await pickPhoneContact(context) : null;
  if (!context.mounted) return;
  final name = TextEditingController(text: picked?.name);
  final ph = TextEditingController(text: phone ?? picked?.phone);
  final role = TextEditingController();
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text('افزودن شماره به پروژه'.tr),
      content: SizedBox(
        width: 420,
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            TextField(
              controller: name,
              decoration: InputDecoration(labelText: 'نام'.tr),
            ),
            TextField(
              controller: ph,
              keyboardType: TextInputType.phone,
              textDirection: TextDirection.ltr,
              decoration: InputDecoration(labelText: 'شماره'.tr),
            ),
            TextField(
              controller: role,
              decoration: InputDecoration(
                labelText: 'نقش (کارفرما، ناظر، …)'.tr,
              ),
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
          child: Text('افزودن'.tr),
        ),
      ],
    ),
  );
  if (ok == true && ph.text.trim().isNotEmpty) {
    final other = state.contactForPhone(ph.text);
    if (other != null && other.projectId != projectId && context.mounted) {
      toast(
        context,
        'این شماره در پروژهٔ «{0}» هم ثبت است.'.trArgs([state.project(other.projectId)?.name]),
      );
    }
    await state.addContact(
      projectId,
      name.text.trim().isEmpty ? ph.text.trim() : name.text.trim(),
      ph.text.trim(),
      role: role.text.trim().isEmpty ? null : role.text.trim(),
    );
  }
}

String prettyJson(Object o) => const JsonEncoder.withIndent('  ').convert(o);
