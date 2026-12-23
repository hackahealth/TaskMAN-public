import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import 'common.dart';
import 'contracts_page.dart' show ContractDateField, contractDay, contractDayText;

Map<String, String> get issuePurposes => {
  'for_review': 'جهت بررسی'.tr,
  'for_approval': 'جهت تأیید'.tr,
  'for_information': 'جهت اطلاع'.tr,
  'for_construction': 'جهت اجرا'.tr,
  'as_built': 'چون‌ساخت'.tr,
};

Color reviewColor(Object? effect) => switch (effect) {
  'approved' || 'approved_with_comments' => Colors.green,
  'revise' => Colors.orange,
  'rejected' => Colors.red,
  _ => Colors.blueGrey,
};

/// A dialog whose save button waits for the server and stays open with the message when it refuses.
Future<bool> saveDialog(BuildContext context, {required String title, required List<Widget> Function(StateSetter set) fields, required Future<void> Function() save}) async {
  var busy = false;
  String? error;
  return await showDialog<bool>(
        context: context,
        builder: (ctx) => StatefulBuilder(
          builder: (ctx, set) => AlertDialog(
            title: Text(title),
            content: SizedBox(
              width: 520,
              child: SingleChildScrollView(
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    ...fields(set),
                    if (error != null)
                      Padding(
                        padding: const EdgeInsets.only(top: 12),
                        child: Text(error!, style: TextStyle(color: Theme.of(ctx).colorScheme.error)),
                      ),
                  ],
                ),
              ),
            ),
            actions: [
              TextButton(onPressed: busy ? null : () => Navigator.pop(ctx, false), child: Text('لغو'.tr)),
              FilledButton(
                onPressed: busy
                    ? null
                    : () async {
                        set(() {
                          busy = true;
                          error = null;
                        });
                        try {
                          await save();
                          if (ctx.mounted) Navigator.pop(ctx, true);
                        } catch (e) {
                          if (ctx.mounted) {
                            set(() {
                              busy = false;
                              error = '$e';
                            });
                          }
                        }
                      },
                child: Text('ذخیره'.tr),
              ),
            ],
          ),
        ),
      ) ??
      false;
}

/// Revision register of one document: issues, transmittals and the answers of the client.
class DocRegisterPage extends StatefulWidget {
  const DocRegisterPage({super.key, required this.projectId, required this.fileId, required this.canEdit});
  final String projectId, fileId;
  final bool canEdit;
  @override
  State<DocRegisterPage> createState() => _DocRegisterPageState();
}

class _DocRegisterPageState extends State<DocRegisterPage> {
  Map<String, dynamic>? data;
  Object? error;
  Api get api => context.read<Api>();

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final r = await api.tool('get_document_revisions', {'file_id': widget.fileId});
      if (mounted) setState(() => data = r);
    } catch (e) {
      if (mounted) setState(() => error = e);
    }
  }

  Future<void> _issue() async {
    final rev = TextEditingController(text: '${data!['revision'] ?? ''}'), note = TextEditingController();
    var purpose = 'for_approval';
    int? due, at;
    Map<String, dynamic>? r;
    await saveDialog(
      context,
      title: 'ثبت صدور ویرایش'.tr,
      fields: (set) => [
        TextField(controller: rev, textDirection: TextDirection.ltr, decoration: const InputDecoration(labelText: 'Rev')),
        DropdownButtonFormField<String>(
          initialValue: purpose,
          decoration: InputDecoration(labelText: 'هدف ارسال'.tr),
          items: [for (final e in issuePurposes.entries) DropdownMenuItem(value: e.key, child: Text(e.value))],
          onChanged: (v) => purpose = v ?? purpose,
        ),
        TextField(controller: note, decoration: InputDecoration(labelText: 'شرح تغییرات'.tr)),
        ContractDateField(label: 'تاریخ صدور'.tr, value: at, onChanged: (v) => set(() => at = v)),
        ContractDateField(label: 'مهلت پاسخ'.tr, value: due, onChanged: (v) => set(() => due = v)),
      ],
      save: () async => r = await api.tool('issue_document_revision', {
        'file_id': widget.fileId,
        'revision': rev.text.trim(),
        'purpose': purpose,
        if (note.text.trim().isNotEmpty) 'change_note': note.text.trim(),
        if (at != null) 'issued_at': contractDayText(at),
        if (due != null) 'reply_due': contractDayText(due),
      }),
    );
    if (r != null && mounted) setState(() => data = r);
  }

  Future<void> _review(Map issue) async {
    final codes = ((data!['review_codes'] ?? []) as List).cast<Map>();
    var code = '${issue['review_code'] ?? codes.first['code']}';
    if (!codes.any((c) => '${c['code']}' == code)) code = '${codes.first['code']}';
    final ref = TextEditingController(text: '${issue['review_ref'] ?? ''}'), note = TextEditingController(text: '${issue['review_note'] ?? ''}');
    int? at = contractDay(issue['reviewed_at']);
    final files = [...((issue['review_files'] ?? []) as List).cast<String>()];
    final picked = <PlatformFile>[];
    Map<String, dynamic>? r;
    await saveDialog(
      context,
      title: 'نتیجهٔ بررسی کارفرما — Rev {0}'.trArgs([issue['revision'] ?? '—']),
      fields: (set) => [
        DropdownButtonFormField<String>(
          initialValue: code,
          decoration: InputDecoration(labelText: 'کد بررسی'.tr),
          items: [for (final c in codes) DropdownMenuItem(value: '${c['code']}', child: Text('${c['code']} – ${c['label']}'))],
          onChanged: (v) => code = v ?? code,
        ),
        TextField(controller: ref, decoration: InputDecoration(labelText: 'شمارهٔ نامه یا کامنت‌شیت'.tr)),
        TextField(controller: note, minLines: 2, maxLines: 6, decoration: InputDecoration(labelText: 'نظرات'.tr)),
        ContractDateField(label: 'تاریخ پاسخ'.tr, value: at, onChanged: (v) => set(() => at = v)),
        ListTile(
          contentPadding: EdgeInsets.zero,
          leading: const Icon(Icons.attach_file),
          title: Text('پیوست کامنت‌شیت'.tr),
          subtitle: files.isEmpty && picked.isEmpty
              ? null
              : Text([if (files.isNotEmpty) '{0} فایل ثبت‌شده'.trArgs([faDigits(files.length)]), for (final f in picked) f.name].join('، ')),
          onTap: () async {
            final f = await FilePicker.pickFiles();
            if (f.isNotEmpty) set(() => picked.addAll(f));
          },
        ),
      ],
      save: () async {
        while (picked.isNotEmpty) {
          final f = picked.first;
          final folder = '${data!['doc_code'] ?? widget.fileId.substring(0, 8)}'.replaceAll(RegExp(r'[^A-Za-z0-9._-]+'), '-');
          final up = await api.uploadProjectFile(widget.projectId, '_portal/comment-sheets/$folder/${DateTime.now().millisecondsSinceEpoch}_${f.name}', await f.readAsBytes(), f.name);
          files.add('${up['file_id']}');
          picked.removeAt(0); // a retry never uploads the same file twice
        }
        r = await api.tool('record_document_review', {
          'file_id': widget.fileId,
          'issue_id': issue['id'],
          'code': code,
          if (ref.text.trim().isNotEmpty) 'ref': ref.text.trim(),
          if (note.text.trim().isNotEmpty) 'note': note.text.trim(),
          if (at != null) 'reviewed_at': contractDayText(at),
          if (files.isNotEmpty) 'file_ids': files,
        });
      },
    );
    if (r != null && mounted) setState(() => data = r);
  }

  @override
  Widget build(BuildContext context) {
    final d = data;
    if (d == null) {
      return Scaffold(
        appBar: AppBar(title: Text('دفتر ویرایش‌ها'.tr)),
        body: Center(child: error == null ? const CircularProgressIndicator() : Text('$error')),
      );
    }
    final issues = ((d['issues'] ?? []) as List).cast<Map>();
    return Scaffold(
      appBar: AppBar(title: Text('${d['doc_code'] ?? 'دفتر ویرایش‌ها'.tr}', textDirection: TextDirection.ltr)),
      floatingActionButton: widget.canEdit
          ? FloatingActionButton.extended(onPressed: _issue, icon: const Icon(Icons.add), label: Text('ثبت صدور ویرایش'.tr))
          : null,
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 96),
        children: [
          Text('${d['title'] ?? ''}', style: Theme.of(context).textTheme.titleLarge),
          if (d['client_doc_code'] != null)
            Text('کد کارفرما: {0}'.trArgs(['\u2066${d['client_doc_code']}\u2069'])),
          const SizedBox(height: 8),
          Wrap(spacing: 8, children: [Chip(label: Text('Rev ${d['revision'] ?? '—'}')), Chip(label: Text(docStatuses[d['status']] ?? '${d['status'] ?? '—'}'))]),
          const SizedBox(height: 8),
          if (issues.isEmpty) EmptyHint('هنوز ویرایشی صادر نشده است. ترنسمیتال و درگاه کارفرما خودکار اینجا ثبت می‌شوند.'.tr, icon: Icons.history_edu),
          for (final i in issues) _card(i),
        ],
      ),
    );
  }

  Widget _card(Map i) {
    final t = Theme.of(context);
    final small = t.textTheme.bodySmall;
    final files = (i['review_files'] ?? []) as List;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Wrap(
              spacing: 8,
              runSpacing: 4,
              crossAxisAlignment: WrapCrossAlignment.center,
              children: [
                Text('Rev ${i['revision'] ?? '—'}', style: t.textTheme.titleMedium),
                Chip(label: Text(issuePurposes[i['purpose']] ?? '${i['purpose']}'), visualDensity: VisualDensity.compact),
                if (i['review_code'] != null)
                  Chip(
                    visualDensity: VisualDensity.compact,
                    side: BorderSide(color: reviewColor(i['review_effect'])),
                    label: Text('${i['review_code']} – ${i['review_label']}', style: TextStyle(color: reviewColor(i['review_effect']))),
                  ),
                if (i['reply_overdue'] == true)
                  Text('مهلت پاسخ گذشته'.tr, style: TextStyle(color: t.colorScheme.error))
                else if (i['waiting'] == true)
                  Text('در انتظار پاسخ کارفرما'.tr, style: small),
                if (i['current'] != true) Text('ویرایش قبلی'.tr, style: small),
              ],
            ),
            Text(
              [
                'صدور: {0}'.trArgs([jDate(contractDay(i['issued_at']))]),
                if (i['transmittal'] != null) 'ترنسمیتال {0}'.trArgs(['\u2066${i['transmittal']}\u2069']),
                if (i['reply_due'] != null) 'مهلت پاسخ: {0}'.trArgs([jDate(contractDay(i['reply_due']))]),
                if (i['change_note'] != null) '${i['change_note']}',
              ].join(' · '),
              style: small,
            ),
            if (i['review_code'] != null)
              Text(
                [
                  'پاسخ: {0}'.trArgs([jDate(contractDay(i['reviewed_at']))]),
                  if (i['reviewed_by'] != null) '${i['reviewed_by']}',
                  if (i['review_ref'] != null) '${i['review_ref']}',
                  if (files.isNotEmpty) '{0} پیوست'.trArgs([faDigits(files.length)]),
                ].join(' · '),
                style: small,
              ),
            if (i['review_note'] != null) Padding(padding: const EdgeInsets.only(top: 4), child: SelectableText('${i['review_note']}')),
            if (widget.canEdit)
              Align(
                alignment: AlignmentDirectional.centerEnd,
                child: TextButton.icon(
                  onPressed: () => _review(i),
                  icon: const Icon(Icons.rate_review_outlined),
                  label: Text(i['review_code'] == null ? 'ثبت نتیجهٔ بررسی'.tr : 'ویرایش نتیجهٔ بررسی'.tr),
                ),
              ),
          ],
        ),
      ),
    );
  }
}

/// Pattern of the client's document numbers, then the numbers for documents that have none.
Future<void> clientNumbering(BuildContext context, String projectId, {required bool manager}) async {
  final api = context.read<Api>();
  try {
    if (manager) {
      final s = (await api.tool('get_client_document_numbering', {'project_id': projectId}))['scheme'] as Map;
      if (!context.mounted) return;
      final pattern = TextEditingController(text: '${s['pattern']}'.isEmpty ? '{PREFIX}-{DISC}-{TYP}-{SEQ}' : '${s['pattern']}');
      final prefix = TextEditingController(text: '${s['prefix']}'), code = TextEditingController(text: '${s['project_code']}');
      final digits = TextEditingController(text: '${s['digits']}');
      final ok = await saveDialog(
        context,
        title: 'شماره‌گذاری اسناد کارفرما'.tr,
        fields: (_) => [
          for (final (c, label) in [(pattern, 'الگو'.tr), (prefix, 'پیشوند {PREFIX}'.tr), (code, 'کد پروژه نزد کارفرما {PRJ}'.tr), (digits, 'تعداد رقم {SEQ}'.tr)])
            TextField(controller: c, textDirection: TextDirection.ltr, decoration: InputDecoration(labelText: label)),
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Text('{DISC} دیسیپلین، {TYP} نوع سند، {JYY} و {JMM} سال و ماه شمسی، {SEQ} شمارهٔ ردیف است. شماره‌های موجود تغییر نمی‌کنند.'.tr),
          ),
        ],
        save: () => api.tool('save_client_document_numbering', {
          'project_id': projectId, 'pattern': pattern.text.trim(), 'prefix': prefix.text.trim(), 'project_code': code.text.trim(),
          'digits': int.tryParse(digits.text.trim()) ?? 3,
        }),
      );
      if (!ok || !context.mounted) return;
    }
    final r = await api.tool('assign_client_document_codes', {'project_id': projectId});
    if (!context.mounted) return;
    final codes = (r['codes'] as List).cast<Map>(), skipped = (r['skipped'] as List).cast<Map>();
    if (codes.isEmpty && skipped.isEmpty) return toast(context, 'همهٔ مدارک شمارهٔ کارفرما دارند.'.tr);
    final go = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('شمارهٔ کارفرما برای {0} مدرک'.trArgs([faDigits(codes.length)])),
        content: SizedBox(
          width: 560,
          child: ListView(
            shrinkWrap: true,
            children: [
              for (final c in codes) ListTile(dense: true, title: Text('${c['title'] ?? c['doc_code']}'), subtitle: Text('${c['doc_code']}  →  ${c['client_doc_code']}', textDirection: TextDirection.ltr)),
              for (final c in skipped) ListTile(dense: true, leading: const Icon(Icons.warning_amber), title: Text('${c['doc_code']}', textDirection: TextDirection.ltr), subtitle: Text('${c['reason']}')),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('لغو'.tr)),
          FilledButton(onPressed: codes.isEmpty ? null : () => Navigator.pop(ctx, true), child: Text('تخصیص شماره‌ها'.tr)),
        ],
      ),
    );
    if (go != true) return;
    await api.tool('assign_client_document_codes', {'project_id': projectId, 'apply': true, 'file_ids': [for (final c in codes) c['file_id']]});
    if (context.mounted) toast(context, 'شماره‌ها ثبت شد.'.tr);
  } catch (e) {
    if (context.mounted) toast(context, '$e');
  }
}

Map<String, String> get listFields => {
  'doc_code': 'کد داخلی'.tr, 'client_doc_code': 'کد کارفرما'.tr, 'title': 'عنوان'.tr, 'type': 'نوع سند'.tr, 'discipline': 'دیسیپلین'.tr, 'planned_at': 'تاریخ برنامه'.tr,
  'cbs_code': 'CBS', 'weight': 'وزن'.tr, 'qty': 'تعداد'.tr, 'unit_rate': 'نرخ واحد'.tr, 'est_hours': 'ساعت برآوردی'.tr, 'role': 'تخصص'.tr,
};

/// Import of an Excel / CSV document list: column matching, preview, then writing. With a contract the rows are priced too.
class DocListImportPage extends StatefulWidget {
  const DocListImportPage({super.key, required this.projectId, required this.fileId, this.contractId, this.contractVersion});
  final String projectId, fileId;
  final String? contractId;
  final int? contractVersion;
  @override
  State<DocListImportPage> createState() => _DocListImportPageState();

  /// Picks a file, uploads it to the project and opens the preview. True when documents were written.
  static Future<bool> pick(BuildContext context, String projectId, {String? contractId, int? contractVersion}) async {
    final api = context.read<Api>();
    try {
      final files = await FilePicker.pickFiles();
      if (files.isEmpty) return false;
      final f = files.first;
      final up = await api.uploadProjectFile(projectId, '01.Inputs/${f.name}', await f.readAsBytes(), f.name);
      if (!context.mounted) return false;
      return await Navigator.push<bool>(
            context,
            MaterialPageRoute(builder: (_) => DocListImportPage(projectId: projectId, fileId: '${up['file_id']}', contractId: contractId, contractVersion: contractVersion)),
          ) ??
          false;
    } catch (e) {
      if (context.mounted) toast(context, '$e');
      return false;
    }
  }
}

class _DocListImportPageState extends State<DocListImportPage> {
  Map<String, dynamic>? data;
  String? error, sheet;
  int? headerRow;
  Map<String, int?>? columns;
  bool busy = false;

  @override
  void initState() {
    super.initState();
    _run();
  }

  Future<void> _run({bool apply = false}) async {
    setState(() {
      busy = true;
      error = null;
    });
    try {
      final r = await context.read<Api>().tool('import_document_list', {
        'project_id': widget.projectId,
        'file_id': widget.fileId,
        if (sheet != null) 'sheet': sheet,
        if (headerRow != null) 'header_row': headerRow,
        if (columns != null) 'columns': columns,
        if (widget.contractId != null) ...{'contract_id': widget.contractId, 'base_version': widget.contractVersion},
        if (apply) 'apply': true,
      });
      if (!mounted) return;
      if (apply) return Navigator.pop(context, true);
      setState(() => data = r);
    } catch (e) {
      if (mounted) setState(() => error = '$e');
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final src = data?['source'] as Map?;
    final header = ((src?['header'] ?? []) as List).cast<Object?>();
    final rawMap = src?['columns'];
    final map = rawMap is Map ? rawMap : const {}; // an empty map arrives as a list
    final rows = ((data?['rows'] ?? []) as List).cast<Map>();
    final counts = (data?['counts'] ?? {}) as Map;
    final fields = [for (final f in listFields.keys) if (map.containsKey(f)) f];
    final bad = (counts['error'] ?? 0) as int;
    return Scaffold(
      appBar: AppBar(title: Text('ورود فهرست مدارک'.tr)),
      floatingActionButton: rows.isEmpty || bad > 0 || error != null
          ? null
          : FloatingActionButton.extended(onPressed: busy ? null : () => _run(apply: true), icon: const Icon(Icons.check), label: Text('ثبت {0} مدرک'.trArgs([faDigits(rows.length)]))),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 96),
        children: [
          if (busy) const LinearProgressIndicator(),
          if (error != null) Text(error!, style: TextStyle(color: Theme.of(context).colorScheme.error)),
          if (src != null) ...[
            Wrap(
              spacing: 16,
              runSpacing: 8,
              children: [
                SizedBox(
                  width: 240,
                  child: DropdownButtonFormField<String>(
                    initialValue: '${src['sheet']}',
                    isExpanded: true,
                    decoration: InputDecoration(labelText: 'شیت'.tr),
                    items: [for (final s in src['sheets'] as List) DropdownMenuItem(value: '$s', child: Text('$s'))],
                    onChanged: (v) {
                      sheet = v;
                      headerRow = columns = null;
                      _run();
                    },
                  ),
                ),
                SizedBox(
                  width: 160,
                  child: TextFormField(
                    key: ValueKey('${src['sheet']}${src['header_row']}'),
                    initialValue: '${src['header_row']}',
                    decoration: InputDecoration(labelText: 'ردیف عنوان ستون‌ها'.tr),
                    onFieldSubmitted: (v) {
                      headerRow = int.tryParse(v);
                      sheet = '${src['sheet']}';
                      columns = null;
                      _run();
                    },
                  ),
                ),
              ],
            ),
            ExpansionTile(
              title: Text('تطبیق ستون‌ها'.tr),
              children: [
                Wrap(
                  spacing: 16,
                  runSpacing: 8,
                  children: [
                    for (final e in listFields.entries)
                      SizedBox(
                        width: 220,
                        child: DropdownButtonFormField<int?>(
                          key: ValueKey('${e.key}${map[e.key]}'),
                          initialValue: map[e.key] as int?,
                          isExpanded: true,
                          decoration: InputDecoration(labelText: e.value),
                          items: [
                            DropdownMenuItem(value: null, child: Text('ندارد'.tr)),
                            for (var j = 0; j < header.length; j++) DropdownMenuItem(value: j + 1, child: Text('${header[j]}'.isEmpty ? '#${j + 1}' : '${header[j]}')),
                          ],
                          onChanged: (v) {
                            sheet = '${src['sheet']}';
                            headerRow = src['header_row'] as int;
                            columns = {for (final k in listFields.keys) k: map[k] as int?, e.key: v};
                            _run();
                          },
                        ),
                      ),
                  ],
                ),
              ],
            ),
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 12),
              child: Text('جدید: {0} · به‌روزرسانی: {1} · خطا: {2}'.trArgs([faDigits(counts['new']), faDigits(counts['update']), faDigits(bad)])),
            ),
            SingleChildScrollView(
              scrollDirection: Axis.horizontal,
              child: DataTable(
                columns: [DataColumn(label: Text('ردیف'.tr)), DataColumn(label: Text('نتیجه'.tr)), DataColumn(label: Text(listFields['doc_code']!)), for (final f in fields) if (f != 'doc_code') DataColumn(label: Text(listFields[f]!))],
                rows: [
                  for (final r in rows.take(300))
                    DataRow(
                      cells: [
                        DataCell(Text(faDigits(r['line']))),
                        DataCell(
                          r['action'] == 'error'
                              ? Text('${r['error']}', style: TextStyle(color: Theme.of(context).colorScheme.error))
                              : Text(r['action'] == 'new' ? 'جدید'.tr : 'به‌روزرسانی'.tr),
                        ),
                        DataCell(Text('${r['doc_code'] ?? ''}${r['generated_code'] == true ? ' *' : ''}', textDirection: TextDirection.ltr)),
                        for (final f in fields) if (f != 'doc_code') DataCell(Text(f == 'planned_at' && r[f] is int ? jDate(contractDay(r[f])) : '${r[f] ?? ''}')),
                      ],
                    ),
                ],
              ),
            ),
            if (rows.any((r) => r['generated_code'] == true)) Text('* شمارهٔ داخلی خودکار'.tr),
          ],
        ],
      ),
    );
  }
}
