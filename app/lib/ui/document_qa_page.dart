import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import '../store.dart';
import 'common.dart';

class DocumentQaPage extends StatefulWidget {
  const DocumentQaPage({
    super.key,
    required this.fileId,
    required this.projectId,
  });
  final String fileId, projectId;
  @override
  State<DocumentQaPage> createState() => _DocumentQaPageState();
}

class _DocumentQaPageState extends State<DocumentQaPage> {
  final evidence = <String, TextEditingController>{};
  final statuses = <String, String>{};
  final renderId = TextEditingController(),
      renderVersion = TextEditingController();
  Map<String, dynamic>? data;
  String? error;
  bool loading = true, saving = false;
  Map<String, String> get labels => {
    'sources': 'منابع و مفروضات'.tr,
    'identity': 'هویت و مشخصات سند'.tr,
    'fonts': 'فونت‌ها'.tr,
    'bidi': 'راست‌به‌چپ و دوزبانگی'.tr,
    'layout': 'صفحه‌بندی و سرریز'.tr,
    'visual': 'بازبینی بصری'.tr,
  };
  @override
  void initState() {
    super.initState();
    for (final k in labels.keys) {
      evidence[k] = TextEditingController();
      statuses[k] = 'not_checked';
    }
    _load();
  }

  @override
  void dispose() {
    for (final c in evidence.values) {
      c.dispose();
    }
    renderId.dispose();
    renderVersion.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() {
      loading = true;
      error = null;
    });
    try {
      final r = await context.read<Api>().tool('get_document_qa', {
        'file_id': widget.fileId,
      });
      if (!mounted) return;
      data = r;
      final record = r['record'] as Map?;
      final checks = record?['checks'] as Map? ?? {};
      for (final k in labels.keys) {
        final check = checks[k] as Map? ?? {};
        statuses[k] = ['pass', 'fail', 'not_checked'].contains(check['status'])
            ? '${check['status']}'
            : 'not_checked';
        evidence[k]!.text = '${check['evidence'] ?? ''}';
      }
      final render = record?['render'] as Map? ?? {};
      renderId.text = '${render['file_id'] ?? ''}';
      renderVersion.text = '${render['version'] ?? ''}';
    } catch (e) {
      if (mounted) error = '$e';
    }
    if (mounted) setState(() => loading = false);
  }

  Future<void> _save() async {
    if (statuses['visual'] == 'pass' &&
        (renderId.text.trim().isEmpty ||
            int.tryParse(renderVersion.text) == null)) {
      toast(
        context,
        'برای تأیید بصری، شناسه و نسخه فایل رندر را وارد کنید.'.tr,
      );
      return;
    }
    setState(() {
      saving = true;
      error = null;
    });
    try {
      await context.read<Api>().tool('record_document_qa', {
        'file_id': widget.fileId,
        'version': data!['version'],
        'sha256': data!['sha256'],
        'standard_version': data!['standard_version'],
        'checks': {
          for (final k in labels.keys)
            k: {'status': statuses[k], 'evidence': evidence[k]!.text.trim()},
        },
        if (renderId.text.trim().isNotEmpty)
          'render_file_id': renderId.text.trim(),
        if (int.tryParse(renderVersion.text) != null)
          'render_version': int.parse(renderVersion.text),
      });
      if (mounted) await _load();
    } catch (e) {
      if (mounted) setState(() => error = '$e');
    } finally {
      if (mounted) setState(() => saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final canEdit = context.watch<AppState>().canEditProject(widget.projectId);
    return Scaffold(
      appBar: AppBar(
        title: Text('کنترل کیفیت سند'.tr),
        actions: [
          IconButton(
            onPressed: saving ? null : _load,
            icon: const Icon(Icons.refresh),
            tooltip: 'تازه‌سازی'.tr,
          ),
        ],
      ),
      body: loading
          ? const Center(child: CircularProgressIndicator())
          : ListView(
              padding: const EdgeInsets.all(16),
              children: [
                if (error != null)
                  Text(
                    error!,
                    style: TextStyle(
                      color: Theme.of(context).colorScheme.error,
                    ),
                  ),
                if (data != null) ...[
                  Text(
                    data!['passed'] == true
                        ? 'کنترل کیفیت این نسخه تأیید شده است.'.tr
                        : 'این نسخه هنوز تأیید کیفیت ندارد.'.tr,
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                  SelectableText(
                    'v${data!['version']} · standard v${data!['standard_version']}\n${data!['sha256']}',
                  ),
                  Text(
                    'شواهد کنترل‌ها به همین نسخه و محتوای فایل متصل هستند.'.tr,
                  ),
                  for (final entry in labels.entries)
                    Card(
                      child: Padding(
                        padding: const EdgeInsets.all(12),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              entry.value,
                              style: Theme.of(context).textTheme.titleSmall,
                            ),
                            DropdownButton<String>(
                              value: statuses[entry.key],
                              items: [
                                DropdownMenuItem(
                                  value: 'not_checked',
                                  child: Text('بررسی نشده'.tr),
                                ),
                                DropdownMenuItem(
                                  value: 'pass',
                                  child: Text('قبول'.tr),
                                ),
                                DropdownMenuItem(
                                  value: 'fail',
                                  child: Text('رد'.tr),
                                ),
                              ],
                              onChanged: !canEdit || saving
                                  ? null
                                  : (v) => setState(
                                      () => statuses[entry.key] = v!,
                                    ),
                            ),
                            TextField(
                              controller: evidence[entry.key],
                              readOnly: !canEdit || saving,
                              minLines: 1,
                              maxLines: 4,
                              decoration: InputDecoration(
                                labelText: 'شاهد و توضیح بررسی'.tr,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                  TextField(
                    controller: renderId,
                    readOnly: !canEdit || saving,
                    textDirection: TextDirection.ltr,
                    decoration: InputDecoration(
                      labelText: 'شناسه فایل رندر بازبینی‌شده'.tr,
                    ),
                  ),
                  TextField(
                    controller: renderVersion,
                    readOnly: !canEdit || saving,
                    keyboardType: TextInputType.number,
                    decoration: InputDecoration(labelText: 'نسخه فایل رندر'.tr),
                  ),
                  if (canEdit)
                    Padding(
                      padding: const EdgeInsets.only(top: 16),
                      child: FilledButton(
                        onPressed: saving ? null : _save,
                        child: Text('ثبت نتیجه کنترل کیفیت'.tr),
                      ),
                    ),
                ],
              ],
            ),
    );
  }
}
