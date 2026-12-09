import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import 'common.dart';

/// A transcript stays a draft until a person reads it and attaches it to the task.
class VoiceTranscriptPage extends StatefulWidget {
  const VoiceTranscriptPage({
    super.key,
    required this.projectId,
    required this.attachmentId,
  });
  final String projectId, attachmentId;
  @override
  State<VoiceTranscriptPage> createState() => _VoiceTranscriptPageState();
}

class _VoiceTranscriptPageState extends State<VoiceTranscriptPage> {
  Future<Map<String, dynamic>>? data;
  bool busy = false;
  final createdFrom = <String>{};
  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() => setState(() {
    data = context.read<Api>().tool('list_ai_jobs', {
      'project_id': widget.projectId,
      'limit': 100,
    });
  });
  Future<void> _action(String name, Map<String, dynamic> args) async {
    setState(() => busy = true);
    try {
      await context.read<Api>().tool(name, args);
      if (mounted) _load();
    } catch (e) {
      if (mounted) toast(context, '$e');
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _taskFrom(Map row) async {
    if (busy || createdFrom.contains('${row['id']}')) return;
    setState(() => busy = true);
    try {
      final transcript = '${row['result'] ?? ''}';
      final title = await promptText(
        context,
        'عنوان تسک از متن صوت'.tr,
        initial: transcript.length > 100
            ? transcript.substring(0, 100)
            : transcript,
      );
      if (title == null || title.trim().isEmpty || !mounted) return;
      final description = await promptText(
        context,
        'توضیحات تسک'.tr,
        initial: transcript,
        maxLines: 8,
      );
      if (description == null || !mounted) return;
      await context.read<Api>().tool('create_task', {
        'project_id': widget.projectId,
        'title': title.trim(),
        'description': description,
      });
      if (mounted) {
        setState(() => createdFrom.add('${row['id']}'));
        toast(context, 'تسک ساخته شد'.tr);
      }
    } catch (e) {
      if (mounted) toast(context, '$e');
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _askFrom(Map row) async {
    if (busy) return;
    setState(() => busy = true);
    try {
      final question = await promptText(
        context,
        'پرسش از پروژه'.tr,
        initial: '${row['result'] ?? ''}',
        maxLines: 5,
      );
      if (question == null || question.trim().isEmpty || !mounted) return;
      final r = await context.read<Api>().tool('ask_project', {
        'project_id': widget.projectId,
        'question': question.trim(),
        'limit': 5,
      });
      if (!mounted) return;
      final sources = (r['sources'] as List? ?? []).whereType<Map>();
      await showDialog<void>(
        context: context,
        builder: (ctx) => AlertDialog(
          title: Text('پاسخ‌های مستند پروژه'.tr),
          content: SizedBox(
            width: 600,
            child: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  if (sources.isEmpty) Text('منبعی برای پاسخ پیدا نشد.'.tr),
                  for (final hit in sources)
                    Padding(
                      padding: const EdgeInsets.only(bottom: 16),
                      child: SelectableText(
                        '${hit['passage'] ?? ''}\n[${(hit['source'] as Map?)?['doc_code'] ?? (hit['source'] as Map?)?['path'] ?? (hit['source'] as Map?)?['id']}, Rev ${(hit['source'] as Map?)?['doc_revision'] ?? ''}, v${(hit['source'] as Map?)?['version'] ?? (hit['source'] as Map?)?['version_no'] ?? ''}]',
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
    } catch (e) {
      if (mounted) toast(context, '$e');
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text('تبدیل گفتار به متن'.tr),
      actions: [
        IconButton(
          onPressed: busy ? null : _load,
          icon: const Icon(Icons.refresh),
          tooltip: 'تازه‌سازی'.tr,
        ),
      ],
    ),
    body: ListView(
      padding: const EdgeInsets.all(16),
      children: [
        Text(
          'متن استخراج‌شده را با صوت تطبیق دهید؛ ثبت در تسک پس از تأیید شما انجام می‌شود.'
              .tr,
        ),
        FilledButton.icon(
          onPressed: busy
              ? null
              : () => _action('enqueue_ai_job', {
                  'project_id': widget.projectId,
                  'kind': 'voice',
                  'attachment_id': widget.attachmentId,
                  'idempotency_key': 'voice:${widget.attachmentId}',
                }),
          icon: const Icon(Icons.transcribe),
          label: Text('درخواست تبدیل صوت'.tr),
        ),
        FutureBuilder<Map<String, dynamic>>(
          future: data,
          builder: (context, snapshot) {
            if (snapshot.hasError) return Text('${snapshot.error}');
            if (!snapshot.hasData) {
              return const Center(child: CircularProgressIndicator());
            }
            final rows = (snapshot.data!['jobs'] as List? ?? [])
                .whereType<Map>()
                .where(
                  (j) =>
                      j['kind'] == 'voice' &&
                      (j['input'] as Map?)?['attachment_id'] ==
                          widget.attachmentId,
                )
                .toList();
            return Column(
              children: [
                if (rows.isEmpty)
                  Padding(
                    padding: const EdgeInsets.all(16),
                    child: Text('موردی یافت نشد.'.tr),
                  ),
                for (final row in rows)
                  Card(
                    child: Padding(
                      padding: const EdgeInsets.all(12),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text('${row['status']}'),
                          SelectableText(
                            '${row['last_error'] ?? row['result'] ?? ''}',
                          ),
                          if (['review', 'applied'].contains(row['status']))
                            Wrap(
                              children: [
                                TextButton.icon(
                                  onPressed:
                                      busy ||
                                          createdFrom.contains('${row['id']}')
                                      ? null
                                      : () => _taskFrom(row),
                                  icon: const Icon(Icons.add_task),
                                  label: Text(
                                    createdFrom.contains('${row['id']}')
                                        ? 'تسک ساخته شد'.tr
                                        : 'ساخت تسک از متن صوت'.tr,
                                  ),
                                ),
                                TextButton.icon(
                                  onPressed: busy ? null : () => _askFrom(row),
                                  icon: const Icon(
                                    Icons.question_answer_outlined,
                                  ),
                                  label: Text('پرسش از پروژه'.tr),
                                ),
                              ],
                            ),
                          if (row['status'] == 'review')
                            TextButton.icon(
                              onPressed: busy
                                  ? null
                                  : () => _action('apply_ai_transcript', {
                                      'job_id': row['id'],
                                    }),
                              icon: const Icon(Icons.check),
                              label: Text('تأیید متن و ثبت در تسک'.tr),
                            ),
                        ],
                      ),
                    ),
                  ),
                if ((snapshot.data!['total'] as num? ?? 0) > 100)
                  Text('فقط ۱۰۰ کار اخیر بررسی شده است.'.tr),
              ],
            );
          },
        ),
      ],
    ),
  );
}
