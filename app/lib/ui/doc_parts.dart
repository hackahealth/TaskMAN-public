import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import '../save_file.dart';
import 'common.dart';
import 'file_preview.dart';

/// 2.1: one document = a primary file (usually the PDF) plus parts (native DXF/DWG/DOCX, single sheets,
/// attachments). The server may send `parts`, `formats` and `sheets` on a document row; every field is optional.

int? _n(Object? v) => v is num ? v.toInt() : int.tryParse('${v ?? ''}');

String fileExt(Map<String, dynamic> f) {
  final e = f['ext'];
  if (e is String && e.isNotEmpty) return e.toLowerCase();
  final name = '${f['path'] ?? ''}'.split('/').last;
  final dot = name.lastIndexOf('.');
  return dot > 0 ? name.substring(dot + 1).toLowerCase() : '';
}

List<Map<String, dynamic>> docParts(Map<String, dynamic> f) =>
    (f['parts'] is List ? f['parts'] as List : const [])
        .whereType<Map>()
        .map((m) => m.cast<String, dynamic>())
        .toList();

/// Formats of a document with their counts, e.g. {pdf: 1, dxf: 2}. Empty when the server sent nothing about them.
Map<String, int> docFormats(Map<String, dynamic> f) {
  final out = <String, int>{};
  final parts = docParts(f);
  if (parts.isNotEmpty) {
    final own = fileExt(f);
    if (own.isNotEmpty) out[own] = 1;
    for (final p in parts) {
      final e = fileExt(p);
      if (e.isNotEmpty) out[e] = (out[e] ?? 0) + 1;
    }
    return out;
  }
  final formats = f['formats'];
  if (formats is List) {
    for (final e in formats) {
      final k = '$e'.toLowerCase();
      if (k.isNotEmpty) out[k] = (out[k] ?? 0) + 1;
    }
  } else if (formats is Map) {
    formats.forEach((k, v) => out['$k'.toLowerCase()] = _n(v) ?? 1);
  }
  return out;
}

/// "PDF · DXF ×2"
String formatsLabel(Map<String, int> formats) => formats.entries
    .map(
      (e) => e.value > 1
          ? '${e.key.toUpperCase()} ×${faDigits(e.value)}'
          : e.key.toUpperCase(),
    )
    .join(' · ');

int docSheets(Map<String, dynamic> f) =>
    _n(f['sheets']) ??
    docParts(f).where((p) => p['part_kind'] == 'sheet').length;

/// A document has something to expand when it has parts, more than one format or sheets.
bool docHasParts(Map<String, dynamic> f) {
  if (docParts(f).isNotEmpty) return true;
  final formats = docFormats(f);
  return formats.values.fold(0, (a, b) => a + b) > 1 || docSheets(f) > 0;
}

/// Small badges under a document row: revision, formats, sheet count.
class DocBadges extends StatelessWidget {
  const DocBadges(this.f, {super.key, this.expanded});
  final Map<String, dynamic> f;

  /// null: not expandable; otherwise shows an arrow in that state.
  final bool? expanded;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final rev = '${f['revision'] ?? ''}'.trim();
    final formats = docFormats(f);
    final sheets = docSheets(f);
    Widget badge(
      String text, {
      Color? bg,
      Color? fg,
      IconData? icon,
      Key? key,
    }) => Container(
      key: key,
      padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 1),
      decoration: BoxDecoration(
        color: bg ?? scheme.surfaceContainerHighest,
        borderRadius: BorderRadius.circular(8),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          if (icon != null)
            Padding(
              padding: const EdgeInsetsDirectional.only(end: 3),
              child: Icon(icon, size: 12, color: fg),
            ),
          Text(text, style: TextStyle(fontSize: 11, color: fg)),
        ],
      ),
    );
    final items = <Widget>[
      if (rev.isNotEmpty)
        badge(
          'Rev $rev',
          bg: scheme.primaryContainer,
          fg: scheme.onPrimaryContainer,
          key: const ValueKey('rev-badge'),
        ),
      if (formats.isNotEmpty)
        badge(
          formatsLabel(formats),
          icon: Icons.layers_outlined,
          key: const ValueKey('formats-badge'),
        ),
      if (sheets > 0)
        badge(
          '{0} شیت'.trArgs([faDigits(sheets)]),
          icon: Icons.view_carousel_outlined,
        ),
      if (expanded != null)
        Icon(
          expanded! ? Icons.expand_less : Icons.expand_more,
          size: 18,
          color: scheme.primary,
        ),
    ];
    if (items.isEmpty) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsets.only(top: 3),
      child: Wrap(
        spacing: 4,
        runSpacing: 2,
        crossAxisAlignment: WrapCrossAlignment.center,
        children: items,
      ),
    );
  }
}

/// Parts of one document: from the row when the server sent them, otherwise from `document_parts(file_id)`.
/// Each part can be previewed or downloaded with the same code as any file.
class DocPartsList extends StatefulWidget {
  const DocPartsList(this.doc, {super.key});
  final Map<String, dynamic> doc;
  @override
  State<DocPartsList> createState() => _DocPartsListState();
}

class _DocPartsListState extends State<DocPartsList> {
  late Future<List<Map<String, dynamic>>> parts;

  @override
  void initState() {
    super.initState();
    final own = docParts(widget.doc);
    parts = own.isNotEmpty ? Future.value(own) : _fetch();
  }

  Future<List<Map<String, dynamic>>> _fetch() async {
    final r = await context.read<Api>().tool('document_parts', {
      'file_id': widget.doc['id'],
    });
    final list = r['parts'] ?? r['files'] ?? r['items'];
    return (list is List ? list : const [])
        .whereType<Map>()
        .map((m) => m.cast<String, dynamic>())
        .where((m) => m['id'] != widget.doc['id'])
        .toList();
  }

  String _kind(Map<String, dynamic> p) => switch (p['part_kind']) {
    'sheet' =>
      p['sheet_no'] != null
          ? 'شیت {0}'.trArgs([faDigits(p['sheet_no'])])
          : 'شیت'.tr,
    'native' => 'فایل اصلی (نرم‌افزاری)'.tr,
    'attachment' => 'پیوست'.tr,
    _ => 'جزء سند'.tr,
  };

  Future<void> _safe(Future<void> Function() f) async {
    try {
      await f();
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    } catch (e) {
      if (mounted) toast(context, 'خطا: {0}'.trArgs([e]));
    }
  }

  Future<void> _download(Map<String, dynamic> p) => _safe(() async {
    final path = '${p['path'] ?? p['id']}';
    final bytes = await context.read<Api>().download(
      '/api/files/${p['id']}/download',
    );
    final where = await saveBytes(bytes, path.split('/').last);
    if (mounted && !kIsWeb) toast(context, 'ذخیره شد: {0}'.trArgs([where]));
  });

  Widget _tile(Map<String, dynamic> p, {bool primary = false}) {
    final name = '${p['path'] ?? ''}'.split('/').last;
    final ext = fileExt(p).toUpperCase();
    return ListTile(
      key: ValueKey('part-${p['id']}'),
      dense: true,
      contentPadding: const EdgeInsetsDirectional.only(start: 56, end: 8),
      leading: CircleAvatar(
        radius: 14,
        child: Text(
          ext.isEmpty ? '?' : (ext.length > 3 ? ext.substring(0, 3) : ext),
          style: const TextStyle(fontSize: 9),
        ),
      ),
      title: Text(
        name.isEmpty ? '${p['id']}' : name,
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
        textDirection: TextDirection.ltr,
      ),
      subtitle: Text(
        [
          primary ? 'سند اصلی'.tr : _kind(p),
          if (p['version_no'] != null)
            'نسخهٔ {0}'.trArgs([faDigits(p['version_no'])]),
        ].join(' · '),
      ),
      onTap: () => _safe(() => previewFile(context, p)),
      trailing: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          IconButton(
            tooltip: 'پیش‌نمایش آنلاین'.tr,
            icon: const Icon(Icons.visibility_outlined, size: 20),
            onPressed: () => _safe(() => previewFile(context, p)),
          ),
          IconButton(
            tooltip: 'دانلود'.tr,
            icon: const Icon(Icons.download_outlined, size: 20),
            onPressed: () => _download(p),
          ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) =>
      FutureBuilder<List<Map<String, dynamic>>>(
        future: parts,
        builder: (_, s) {
          if (s.hasError) {
            return Padding(
              padding: const EdgeInsetsDirectional.only(start: 56, bottom: 8),
              child: Text('اجزای سند دریافت نشد: {0}'.trArgs([s.error])),
            );
          }
          if (!s.hasData) {
            return const Padding(
              padding: EdgeInsets.all(8),
              child: LinearProgressIndicator(),
            );
          }
          return Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              _tile(widget.doc, primary: true),
              for (final p in s.data!) _tile(p),
              if (s.data!.isEmpty)
                Padding(
                  padding: const EdgeInsetsDirectional.only(
                    start: 56,
                    bottom: 8,
                  ),
                  child: Align(
                    alignment: AlignmentDirectional.centerStart,
                    child: Text('این سند جزء دیگری ندارد.'.tr),
                  ),
                ),
            ],
          );
        },
      );
}
