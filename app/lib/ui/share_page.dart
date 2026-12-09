import 'dart:io';

import 'package:flutter/material.dart';
import 'package:path/path.dart' as p;
import 'package:provider/provider.dart';
import 'package:receive_sharing_intent/receive_sharing_intent.dart';

import '../api.dart';
import '../phone.dart';
import '../store.dart';
import '../sync.dart';
import 'common.dart';
import '../l10n.dart';

/// Shown when text/files are shared into TaskMAN from Telegram, WhatsApp, Bale, Eitaa, SMS apps ...
class SharePage extends StatefulWidget {
  const SharePage({super.key, required this.items});
  final List<SharedMediaFile> items;
  @override
  State<SharePage> createState() => _SharePageState();
}

class _SharePageState extends State<SharePage> {
  late final TextEditingController title;
  late final TextEditingController body;
  String? projectId;
  String? phone;
  bool saving = false;

  List<SharedMediaFile> get files =>
      widget.items.where((f) => f.type != SharedMediaType.text && f.type != SharedMediaType.url).toList();

  @override
  void initState() {
    super.initState();
    final text = widget.items
        .map((f) => f.type == SharedMediaType.text || f.type == SharedMediaType.url ? f.path : (f.message ?? ''))
        .where((s) => s.trim().isNotEmpty)
        .join('\n\n');
    final firstLine = text.trim().split('\n').first;
    title = TextEditingController(
        text: firstLine.isEmpty
            ? (files.isEmpty ? 'پیام'.tr : 'فایل: {0}'.trArgs([p.basename(files.first.path)]))
            : (firstLine.length > 80 ? '${firstLine.substring(0, 80)}…' : firstLine));
    body = TextEditingController(text: text);
    // Detect the project from phone numbers in the message.
    final state = context.read<AppState>();
    for (final ph in extractPhones(text)) {
      final c = state.contactForPhone(ph);
      phone ??= ph;
      if (c != null) {
        projectId = c.projectId;
        phone = ph;
        break;
      }
    }
  }

  Future<void> _save() async {
    setState(() => saving = true);
    final state = context.read<AppState>();
    final api = context.read<Api>();
    final sync = context.read<SyncService>();
    final task = await state.addTask(
      title: title.text.trim().isEmpty ? 'پیام'.tr : title.text.trim(),
      description: body.text.trim(),
      projectId: projectId,
      source: 'share',
      sourceRef: phone,
    );
    var failed = 0;
    if (files.isNotEmpty) {
      try {
        await sync.pushNow();
        for (final f in files) {
          await api.uploadAttachment(await File(f.path).readAsBytes(), p.basename(f.path), id: newId(), taskId: task.id);
        }
        await sync.sync();
      } catch (_) {
        failed = files.length;
      }
    }
    if (!mounted) return;
    toast(context, failed > 0 ? 'تسک ثبت شد ولی فایل‌ها آپلود نشدند (اتصال به سرور)'.tr : 'ثبت شد'.tr);
    Navigator.pop(context);
  }

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    return Scaffold(
      appBar: AppBar(title: Text('ثبت پیام به‌عنوان تسک'.tr)),
      body: ListView(padding: const EdgeInsets.all(16), children: [
        TextField(controller: title, decoration: InputDecoration(labelText: 'عنوان'.tr)),
        const SizedBox(height: 8),
        TextField(controller: body, maxLines: 10, minLines: 3, decoration: InputDecoration(labelText: 'متن'.tr, border: OutlineInputBorder())),
        for (final f in files)
          ListTile(dense: true, leading: const Icon(Icons.attach_file), title: Text(p.basename(f.path))),
        ListTile(
          leading: const Icon(Icons.folder_outlined),
          title: Text(state.project(projectId)?.name ?? 'صندوق ورودی (بدون پروژه)'.tr),
          subtitle: Text('انتخاب پروژه'.tr),
          onTap: () async {
            final pid = await pickProject(context, state, allowInbox: true);
            if (pid != null) setState(() => projectId = pid.isEmpty ? null : pid);
          },
        ),
        const SizedBox(height: 16),
        FilledButton.icon(
          onPressed: saving ? null : _save,
          icon: const Icon(Icons.check),
          label: Text(saving ? 'در حال ثبت…'.tr : 'ثبت'.tr),
        ),
      ]),
    );
  }
}
