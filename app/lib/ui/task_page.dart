import 'package:file_picker/file_picker.dart';
import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../models.dart';
import '../save_file.dart';
import '../store.dart';
import '../sync.dart';
import '../voice.dart';
import 'ai_widgets.dart';
import 'common.dart';
import 'task_form_sections.dart';
import 'timer_widgets.dart';
import 'upgrade16_pages.dart';
import 'task_tree.dart';
import 'voice_transcript_page.dart';
import '../l10n.dart';

class TaskPage extends StatefulWidget {
  const TaskPage({super.key, required this.taskId});
  final String taskId;
  @override
  State<TaskPage> createState() => _TaskPageState();
}

class _TaskPageState extends State<TaskPage> {
  late final TextEditingController title;
  late final TextEditingController desc;
  bool dirty = false;
  bool uploading = false;

  @override
  void initState() {
    super.initState();
    final t = context.read<AppState>().task(widget.taskId);
    title = TextEditingController(text: t?.title);
    desc = TextEditingController(text: t?.description);
  }

  Future<void> _save(AppState state, Task t) async {
    if (!dirty) return;
    final descChanged = (t.description ?? '').trim() != desc.text.trim();
    t
      ..title = title.text.trim().isEmpty ? t.title : title.text.trim()
      ..description = desc.text.trim();
    await state.saveTask(t, descriptionChanged: descChanged);
    dirty = false;
  }

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final t = state.task(widget.taskId);
    if (t == null) return Scaffold(body: EmptyHint('تسک پیدا نشد'.tr));
    final project = state.project(t.projectId);
    final parent = state.task(t.parentId);
    return PopScope(
      onPopInvokedWithResult: (_, _) => _save(state, t),
      child: Scaffold(
        appBar: AppBar(
          title: Text(project?.name ?? 'صندوق ورودی'.tr),
          actions: [
            const TimerAction(),
            if (dirty) IconButton(icon: const Icon(Icons.save), tooltip: 'ذخیره'.tr, onPressed: () => setState(() => _save(state, t))),
            IconButton(
              icon: const Icon(Icons.assignment_outlined),
              tooltip: 'قرارداد اجرای تسک'.tr,
              onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => TaskContractPage(taskId: t.id))),
            ),
            if (state.moduleAllowed('ai'))
              IconButton(
                icon: const Icon(Icons.alt_route),
                tooltip: 'پیشنهاد مدل برای این تسک'.tr,
                onPressed: () => showModelRecommendation(context, t.id),
              ),
            IconButton(icon: const Icon(Icons.more_vert), onPressed: () => taskMenu(context, state, t)),
          ],
        ),
        body: Center(child: ConstrainedBox(constraints: const BoxConstraints(maxWidth: 920), child: ListView(padding: const EdgeInsets.all(16), children: [
          if (parent != null)
            ActionChip(
              avatar: const Icon(Icons.subdirectory_arrow_left, size: 16),
              label: Text(parent.title),
              onPressed: () => Navigator.pushReplacement(context, MaterialPageRoute(builder: (_) => TaskPage(taskId: parent.id))),
            ),
          TextField(
            controller: title,
            style: Theme.of(context).textTheme.titleLarge,
            decoration: InputDecoration(border: InputBorder.none, hintText: 'عنوان'.tr),
            onChanged: (_) => setState(() => dirty = true),
          ),
          DelayRiskBanner(t),
          TaskPropsSection(t),
          const SizedBox(height: 8),
          Wrap(spacing: 8, runSpacing: 4, children: [
            Chip(avatar: Icon(sourceIcon(t.source), size: 16), label: Text(sourceLabels[t.source] ?? t.source)),
          ]),
          const Divider(),
          TaskPeopleSection(t),
          const SizedBox(height: 12),
          TextField(
            controller: desc,
            maxLines: null,
            minLines: 4,
            decoration: InputDecoration(
              labelText: 'توضیحات'.tr,
              hintText: 'جزئیات، توضیحات تماس، کارهای بعدی…'.tr,
              border: OutlineInputBorder(),
            ),
            onChanged: (_) => setState(() => dirty = true),
          ),
          if ((t.descChangedAt ?? 0) > (t.processedAt ?? 0) && (t.description ?? '').isNotEmpty)
            Padding(
              padding: EdgeInsets.only(top: 4),
              child: Text('⏳ منتظر پردازش هوش مصنوعی (ساخت زیرتسک از کارهای بعدی)'.tr, style: TextStyle(fontSize: 12)),
            ),
          ChecklistEditor(t),
          ScheduleSection(t),
          DependenciesSection(t),
          TimerSection(t),
          const SizedBox(height: 12),
          if (t.inReview || t.reviewState == 'rejected') ...[
            _ReviewCard(t),
            const SizedBox(height: 12),
          ],
          AiSuggestionCard(key: ValueKey('ai-${t.id}'), taskId: t.id),
          if (t.result != null && t.result!.isNotEmpty) ...[
            const SizedBox(height: 12),
            Card(child: ListTile(leading: const Icon(Icons.check_circle_outline), title: Text('نتیجه'.tr), subtitle: Text(t.result!))),
          ],
          const SizedBox(height: 16),
          Row(children: [
            Text('زیرتسک‌ها'.tr, style: Theme.of(context).textTheme.titleMedium),
            const Spacer(),
            TextButton.icon(
              icon: const Icon(Icons.add),
              label: Text('زیرتسک'.tr),
              onPressed: () async {
                final s = await promptText(context, 'زیرتسک جدید'.tr);
                if (s != null && s.trim().isNotEmpty) await state.addTask(title: s.trim(), projectId: t.projectId, parentId: t.id);
              },
            ),
          ]),
          SizedBox(height: (state.descendants(t.id).length * 56.0).clamp(56, 400), child: TaskTree(roots: state.children(t.id), showDone: true)),
          const Divider(),
          Row(children: [
            Text('پیوست‌ها'.tr, style: Theme.of(context).textTheme.titleMedium),
            const Spacer(),
            if (uploading) const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2)),
            IconButton(
              tooltip: 'ضبط ویس'.tr,
              icon: const Icon(Icons.mic),
              onPressed: () => addVoiceNote(context, state, task: t),
            ),
            TextButton.icon(icon: const Icon(Icons.attach_file), label: Text('افزودن'.tr), onPressed: uploading ? null : () => _attach(t)),
          ]),
          ValueListenableBuilder(
            valueListenable: UploadQueue.changes,
            builder: (_, _, _) => FutureBuilder(
              future: UploadQueue.of(state.db, t.id),
              builder: (_, s) => Column(children: [
                for (final q in s.data ?? <QueuedUpload>[])
                  q.kind == 'voice'
                      ? VoicePlayer(key: ValueKey(q.id), queued: q, label: jDate(q.createdAt, time: true))
                      : ListTile(dense: true, leading: const Icon(Icons.cloud_upload_outlined), title: Text(q.fileName),
                          subtitle: Text(q.lastError ?? 'منتظر اینترنت برای ارسال'.tr)),
              ]),
            ),
          ),
          FutureBuilder(
            future: state.attachmentsOf(t.id),
            builder: (_, s) => Column(children: [
              for (final a in s.data ?? <Attachment>[])
                if (a.kind == 'voice')
                  Column(children: [VoicePlayer(
                      key: ValueKey(a.id),
                      attachment: a,
                      api: context.read<Api>(),
                      label: '${jDate(a.createdAt, time: true)} · ${fileSize(a.size ?? 0)}'),
                    if (t.projectId != null && state.moduleAllowed('ai')) TextButton.icon(
                      icon: const Icon(Icons.transcribe), label: Text('تبدیل گفتار به متن'.tr),
                      onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => VoiceTranscriptPage(projectId: t.projectId!, attachmentId: a.id))),
                    ),
                  ])
                else
                ListTile(
                  dense: true,
                  leading: Icon(a.kind == 'audio' ? Icons.mic : Icons.insert_drive_file_outlined),
                  title: Text(a.fileName ?? ''),
                  subtitle: Text('${fileSize(a.size ?? 0)} · ${jDate(a.createdAt, time: true)}'),
                  trailing: IconButton(icon: const Icon(Icons.download), onPressed: () => _download(a)),
                ),
            ]),
          ),
          const Divider(),
          CommentsSection(t),
          const Divider(),
          Text('هیستوری'.tr, style: Theme.of(context).textTheme.titleMedium),
          FutureBuilder(
            future: state.historyOfTask(t.id),
            builder: (_, s) => SizedBox(height: 300, child: HistoryList(s.data ?? const [])),
          ),
        ]))),
      ),
    );
  }

  Future<void> _attach(Task t) async {
    final api = context.read<Api>();
    final sync = context.read<SyncService>();
    final state = context.read<AppState>();
    final f = await FilePicker.pickFile();
    if (f == null) return;
    setState(() => uploading = true);
    try {
      await sync.pushNow(); // task must exist on the server
      final bytes = await f.readAsBytes();
      await api.uploadAttachment(bytes, f.name, id: newId(), taskId: t.id);
      await state.log(t.projectId, t.id, 'task_updated', 'پیوست: {0}'.trArgs([f.name]));
      await sync.sync();
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    } finally {
      if (mounted) setState(() => uploading = false);
    }
  }

  Future<void> _download(Attachment a) async {
    try {
      final bytes = await context.read<Api>().download('/api/attachments/${a.id}');
      final where = await saveBytes(bytes, a.fileName ?? a.id);
      if (mounted && !kIsWeb) toast(context, 'ذخیره شد: {0}'.trArgs([where]));
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
  }
}


/// AI work awaiting review: the result and approve / send back. A second model can also review it (review_task).
class _ReviewCard extends StatefulWidget {
  const _ReviewCard(this.t);
  final Task t;
  @override
  State<_ReviewCard> createState() => _ReviewCardState();
}

class _ReviewCardState extends State<_ReviewCard> {
  bool busy = false;

  Future<void> _review(bool approve) async {
    final api = context.read<Api>();
    final sync = context.read<SyncService>();
    String? note;
    if (!approve) {
      note = await promptText(context, 'چه چیزی باید اصلاح شود؟'.tr);
      if (note == null || note.trim().isEmpty) return;
    }
    setState(() => busy = true);
    try {
      await sync.pushNow();
      await api.tool('review_task', {'task_id': widget.t.id, 'verdict': approve ? 'approve' : 'reject', 'note': ?note?.trim()});
      await sync.sync();
      if (mounted) toast(context, approve ? 'تأیید شد'.tr : 'برای اصلاح برگشت'.tr);
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final t = widget.t;
    final rejected = t.reviewState == 'rejected' && !t.inReview;
    return Card(
      color: (rejected ? Colors.orange : Colors.blue).withValues(alpha: 0.08),
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            Icon(rejected ? Icons.replay : Icons.fact_check_outlined),
            const SizedBox(width: 8),
            Expanded(
              child: Text(
                rejected
                    ? 'برای اصلاح برگشت{0}'.trArgs([t.reviewBy == null ? '' : ' (${t.reviewBy})'])
                    : 'منتظر بازبینی: کار {0} تمام شده'.trArgs([t.doneBy ?? t.assigneeName ?? 'هوش مصنوعی'.tr]),
                style: Theme.of(context).textTheme.titleSmall,
              ),
            ),
          ]),
          if ((t.reviewNote ?? '').isNotEmpty) Padding(padding: const EdgeInsets.only(top: 6), child: Text('«${t.reviewNote}»')),
          if (t.inReview) ...[
            const SizedBox(height: 4),
            Text('نتیجه را بخوانید و تأیید کنید، یا یک مدل دیگر آن را بازبینی کند (کار «بازبینی» در تنظیمات هوش مصنوعی).'.tr,
                style: TextStyle(fontSize: 12)),
            const SizedBox(height: 8),
            Wrap(spacing: 8, children: [
              FilledButton.icon(
                  onPressed: busy ? null : () => _review(true), icon: const Icon(Icons.check), label: Text('تأیید و بستن'.tr)),
              OutlinedButton.icon(
                  onPressed: busy ? null : () => _review(false), icon: const Icon(Icons.undo), label: Text('برگشت برای اصلاح'.tr)),
            ]),
          ],
        ]),
      ),
    );
  }
}
