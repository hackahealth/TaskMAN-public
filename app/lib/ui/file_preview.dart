import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import 'preview_frame.dart';
import '../l10n.dart';

Future<void> previewFile(
  BuildContext context,
  Map<String, dynamic> file,
) async {
  final api = context.read<Api>();
  final versions = await api.tool('file_history', {'file_id': file['id']});
  if (!context.mounted) return;
  await showDialog<void>(
    context: context,
    builder: (ctx) => Dialog.fullscreen(child: _FilePreview(file, versions)),
  );
}

class _FilePreview extends StatefulWidget {
  const _FilePreview(this.file, this.versions);
  final Map<String, dynamic> file, versions;
  @override
  State<_FilePreview> createState() => _FilePreviewState();
}

class _FilePreviewState extends State<_FilePreview> {
  int? version;
  bool wordPdf = false;
  Future<Map<String, dynamic>>? data;
  @override
  void initState() {
    super.initState();
    version = (widget.file['version_no'] as num?)?.toInt();
    _load();
  }

  void _load() {
    setState(() { data = context.read<Api>().tool('create_preview', {
        'file_id': widget.file['id'],
        if (version != null) 'version': version,
      }); });
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text(widget.file['doc_title'] ?? widget.file['path']),
      leading: IconButton(
        icon: const Icon(Icons.close),
        onPressed: () => Navigator.pop(context),
      ),
      actions: [
        DropdownButton<int>(
          value: version,
          items: [
            for (final v in (widget.versions['versions'] as List))
              DropdownMenuItem(
                value: (v['version'] as num).toInt(),
                child: Text('نسخه {0}'.trArgs([v['version']])),
              ),
          ],
          onChanged: (v) {
            version = v;
            _load();
          },
        ),
        if ((widget.file['path'] as String).toLowerCase().endsWith('.docx'))
          TextButton(
            onPressed: () => setState(() => wordPdf = !wordPdf),
            child: Text(wordPdf ? 'نمای محتوای ورد'.tr : 'نمای PDF صفحه‌بندی‌شده'.tr),
          ),
        IconButton(
          tooltip: 'تازه‌سازی پیش‌نمایش'.tr,
          icon: const Icon(Icons.refresh),
          onPressed: _load,
        ),
      ],
    ),
    body: FutureBuilder<Map<String, dynamic>>(
      future: data,
      builder: (_, s) {
        if (s.hasError) {
          return Center(child: Text('پیش‌نمایش ممکن نشد: {0}'.trArgs([s.error])));
        }
        if (!s.hasData) return const Center(child: CircularProgressIndicator());
        final url =
            (s.data!['preview_url'] as String) + (wordPdf ? '?format=pdf' : '');
        return PreviewFrame(url, key: ValueKey(url));
      },
    ),
  );
}
