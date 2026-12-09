import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import 'common.dart';

int? _i(Object? v) => v is num ? v.toInt() : int.tryParse('${v ?? ''}');
List<Map<String, dynamic>> _maps(Object? v) =>
    [for (final x in (v as List? ?? const [])) Map<String, dynamic>.from(x as Map)];

Future<void> _guard(BuildContext context, Future<void> Function() run) async {
  try {
    await run();
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
  }
}

Widget _field(TextEditingController c, String label, {int lines = 1, String? hint, bool ltr = false}) => Padding(
      padding: const EdgeInsets.symmetric(vertical: 6),
      child: TextField(
        controller: c,
        minLines: lines,
        maxLines: lines == 1 ? 1 : lines + 6,
        textDirection: ltr ? TextDirection.ltr : null,
        decoration: InputDecoration(labelText: label, hintText: hint, border: const OutlineInputBorder()),
      ),
    );

// ---------------------------------------------------------------------------------------------------------------------
// Project document standard
// ---------------------------------------------------------------------------------------------------------------------

/// The versioned document standard of a project: language, fonts, page, letter numbering and the issue stages with the
/// code each party uses. Every save makes a new version; old versions stay readable.
class StandardsPage extends StatefulWidget {
  const StandardsPage({super.key, required this.projectId, required this.canEdit});
  final String projectId;
  final bool canEdit;
  @override
  State<StandardsPage> createState() => _StandardsPageState();
}

class _StandardsPageState extends State<StandardsPage> {
  bool loading = true;
  int version = 0;
  Map<String, dynamic> data = {};
  String language = 'fa';
  String pageSize = 'A4';
  final fontFa = TextEditingController();
  final fontEn = TextEditingController();
  final fontSize = TextEditingController();
  final formulaFont = TextEditingController();
  final fallbackFont = TextEditingController();
  final headingSize = TextEditingController();
  final tableSize = TextEditingController();
  final applicableCodes = TextEditingController();
  final margin = TextEditingController();
  final pattern = TextEditingController();
  List<Map<String, TextEditingController>> stages = [];

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    await _guard(context, () async {
      final r = await context.read<Api>().tool('get_project_standards', {'project_id': widget.projectId});
      version = _i(r['version']) ?? 0;
      data = r['data'] is Map ? Map<String, dynamic>.from(r['data'] as Map) : {};
      final font = data['fonts'] is Map ? data['fonts'] as Map : data['font'] is Map ? data['font'] as Map : const {};
      final page = data['page'] is Map ? data['page'] as Map : const {};
      final letter = data['letter'] is Map ? data['letter'] as Map : const {};
      language = ['fa', 'en', 'bilingual'].contains(data['language']) ? data['language'] as String : 'fa';
      pageSize = '${page['size'] ?? 'A4'}'.toUpperCase() == 'LETTER' ? 'LETTER' : 'A4';
      fontFa.text = '${font['fa'] ?? 'Vazirmatn'}';
      fontEn.text = '${font['en'] ?? 'Calibri'}';
      fontSize.text = '${font['size'] ?? 11}';
      formulaFont.text = '${font['formula'] ?? 'Cambria Math'}';
      fallbackFont.text = '${font['fallback'] ?? ''}';
      headingSize.text = '${font['heading_size'] ?? 14}';
      tableSize.text = '${font['table_size'] ?? 10}';
      applicableCodes.text = (data['applicable_codes'] as List? ?? []).map((x) => x is Map ? '${x['code'] ?? ''} | ${x['edition'] ?? ''}'.trim() : '$x').join('\n');
      margin.text = '${page['margin_mm'] ?? 20}';
      pattern.text = '${letter['number_pattern'] ?? '{code}-L-{seq:000}'}';
      stages = [
        for (final s in _maps(data['issue_stages']))
          {
            'id': TextEditingController(text: '${s['id'] ?? ''}'),
            'title': TextEditingController(text: '${s['label'] ?? s['title'] ?? ''}'),
            for (final p in _parties) p: TextEditingController(text: '${(s['codes'] as Map?)?[p] ?? ''}'),
          },
      ];
    });
    if (mounted) setState(() => loading = false);
  }

  @override
  void dispose() {
    for (final c in [fontFa, fontEn, fontSize, formulaFont, fallbackFont, headingSize, tableSize, applicableCodes, margin, pattern]) { c.dispose(); }
    for (final row in stages) { for (final c in row.values) { c.dispose(); } }
    super.dispose();
  }

  static const _parties = ['contractor', 'consultant', 'client'];
  Map<String, String> get _partyLabels =>
      {'contractor': 'پیمانکار'.tr, 'consultant': 'مشاور'.tr, 'client': 'کارفرما'.tr};

  Future<void> _save() async {
    final out = Map<String, dynamic>.from(data);
    out['language'] = language;
    final fonts = {...(data['fonts'] is Map ? Map<String, dynamic>.from(data['fonts'] as Map) : data['font'] is Map ? Map<String, dynamic>.from(data['font'] as Map) : <String, dynamic>{}), 'fa': fontFa.text.trim(), 'en': fontEn.text.trim(), 'size': num.tryParse(fontSize.text.trim()) ?? 11, 'formula': formulaFont.text.trim(), 'fallback': fallbackFont.text.trim(), 'heading_size': num.tryParse(headingSize.text) ?? 14, 'table_size': num.tryParse(tableSize.text) ?? 10};
    out['fonts'] = fonts;
    out['font'] = fonts;
    out['applicable_codes'] = applicableCodes.text.split('\n').map((s) => s.trim()).where((s) => s.isNotEmpty).map((s) { final parts = s.split('|'); return {'code': parts.first.trim(), 'edition': parts.length > 1 ? parts.sublist(1).join('|').trim() : ''}; }).toList();
    out['page'] = {...(data['page'] is Map ? Map<String, dynamic>.from(data['page'] as Map) : <String, dynamic>{}), 'size': pageSize, 'margin_mm': num.tryParse(margin.text.trim()) ?? 20};
    out['letter'] = {...(data['letter'] is Map ? Map<String, dynamic>.from(data['letter'] as Map) : {}), 'number_pattern': pattern.text.trim()};
    out['issue_stages'] = [
      for (final s in stages)
        {
          'id': s['id']!.text.trim(),
          if (s['title']!.text.trim().isNotEmpty) 'label': s['title']!.text.trim(),
          'codes': {for (final p in _parties) p: s[p]!.text.trim()},
        },
    ];
    await _guard(context, () async {
      final r = await context.read<Api>().tool('save_project_standards', {
        'project_id': widget.projectId,
        'base_version': version,
        'data': out,
      });
      version = _i(r['version']) ?? version + 1;
      data = out;
      if (mounted) {
        setState(() {});
        toast(context, 'نسخهٔ {0} استاندارد ذخیره شد'.trArgs([faDigits(version)]));
      }
    });
  }

  @override
  Widget build(BuildContext context) {
    final edit = widget.canEdit;
    return Scaffold(
      appBar: AppBar(
        title: Text('استاندارد اسناد پروژه'.tr),
        actions: [if (edit && !loading) IconButton(icon: const Icon(Icons.save), tooltip: 'ذخیره'.tr, onPressed: _save)],
      ),
      body: loading
          ? const Center(child: CircularProgressIndicator())
          : AbsorbPointer(
              absorbing: !edit,
              child: ListView(
                padding: const EdgeInsets.all(16),
                children: [
                  Text(
                    version == 0 ? 'هنوز استانداردی ذخیره نشده است.'.tr : 'نسخهٔ فعلی: {0}'.trArgs([faDigits(version)]),
                    style: Theme.of(context).textTheme.titleSmall,
                  ),
                  if (!edit) Text('فقط مدیر پروژه می‌تواند استاندارد را تغییر دهد.'.tr),
                  const SizedBox(height: 12),
                  DropdownButtonFormField<String>(
                    initialValue: language,
                    decoration: InputDecoration(labelText: 'زبان اسناد'.tr, border: const OutlineInputBorder()),
                    items: [
                      DropdownMenuItem(value: 'fa', child: Text('فارسی'.tr)),
                      DropdownMenuItem(value: 'en', child: Text('انگلیسی'.tr)),
                      DropdownMenuItem(value: 'bilingual', child: Text('دوزبانه'.tr)),
                    ],
                    onChanged: (v) => setState(() => language = v ?? 'fa'),
                  ),
                  _field(fontFa, 'فونت فارسی'.tr, ltr: true),
                  _field(fontEn, 'فونت انگلیسی'.tr, ltr: true),
                  _field(fontSize, 'اندازهٔ فونت'.tr, ltr: true),
                  _field(formulaFont, 'فونت فرمول'.tr, ltr: true),
                  _field(fallbackFont, 'فونت جایگزین مجاز'.tr, ltr: true),
                  _field(headingSize, 'اندازه تیتر'.tr, ltr: true),
                  _field(tableSize, 'اندازه متن جدول'.tr, ltr: true),
                  _field(applicableCodes, 'استانداردهای فنی و ویرایش (هر مورد یک خط)'.tr, lines: 3, ltr: true, hint: 'IEC 62548 | 2023'),
                  DropdownButtonFormField<String>(
                    initialValue: pageSize,
                    decoration: InputDecoration(labelText: 'اندازهٔ صفحه'.tr, border: const OutlineInputBorder()),
                    items: const [
                      DropdownMenuItem(value: 'A4', child: Text('A4')),
                      DropdownMenuItem(value: 'LETTER', child: Text('Letter')),
                    ],
                    onChanged: (v) => setState(() => pageSize = v ?? 'A4'),
                  ),
                  _field(margin, 'حاشیهٔ صفحه (میلی‌متر)'.tr, ltr: true),
                  _field(pattern, 'الگوی شمارهٔ نامه'.tr, ltr: true, hint: '{code}-L-{seq:000}'),
                  const Divider(height: 32),
                  Row(
                    children: [
                      Expanded(child: Text('مراحل صدور (به ترتیب)'.tr, style: Theme.of(context).textTheme.titleMedium)),
                      if (edit)
                        TextButton.icon(
                          icon: const Icon(Icons.add),
                          label: Text('مرحله'.tr),
                          onPressed: () => setState(() => stages.add({
                                for (final k in ['id', 'title', ..._parties]) k: TextEditingController(),
                              })),
                        ),
                    ],
                  ),
                  Text('کد هر مرحله برای هر طرف جدا نوشته می‌شود و فقط در همین پروژه معنی دارد.'.tr,
                      style: Theme.of(context).textTheme.bodySmall),
                  for (var n = 0; n < stages.length; n++)
                    Card(
                      child: Padding(
                        padding: const EdgeInsets.all(12),
                        child: Column(
                          children: [
                            Row(
                              children: [
                                Expanded(child: _field(stages[n]['id']!, 'شناسهٔ مرحله'.tr, ltr: true, hint: 'IFA')),
                                const SizedBox(width: 8),
                                Expanded(flex: 2, child: _field(stages[n]['title']!, 'عنوان'.tr)),
                                if (edit)
                                  IconButton(
                                    icon: const Icon(Icons.delete_outline),
                                    onPressed: () => setState(() => stages.removeAt(n)),
                                  ),
                              ],
                            ),
                            Row(
                              children: [
                                for (final p in _parties) ...[
                                  Expanded(child: _field(stages[n][p]!, _partyLabels[p]!, ltr: true)),
                                  if (p != _parties.last) const SizedBox(width: 8),
                                ],
                              ],
                            ),
                          ],
                        ),
                      ),
                    ),
                ],
              ),
            ),
    );
  }
}

// ---------------------------------------------------------------------------------------------------------------------
// Issue workflow
// ---------------------------------------------------------------------------------------------------------------------

Map<String, String> get issueStatuses =>
    {'pending': 'منتظر تأیید'.tr, 'approved': 'تأیید شده'.tr, 'rejected': 'رد شده'.tr};

/// Ask for an issue of one exact version of a file at a stage of the project standard.
Future<bool> requestIssue(BuildContext context, {required String projectId, required String fileId, int? version}) async {
  final api = context.read<Api>();
  List<Map<String, dynamic>> stages = [];
  try {
    final r = await api.tool('get_project_standards', {'project_id': projectId});
    stages = _maps((r['data'] as Map?)?['issue_stages']);
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
    return false;
  }
  if (!context.mounted) return false;
  if (stages.isEmpty) {
    toast(context, 'اول مراحل صدور را در استاندارد اسناد پروژه تعریف کنید.'.tr);
    return false;
  }
  String stage = '${stages.first['id']}';
  final note = TextEditingController();
  final reason = TextEditingController();
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, setS) => AlertDialog(
        title: Text('درخواست صدور'.tr),
        content: SizedBox(
          width: 480,
          child: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                DropdownButtonFormField<String>(
                  initialValue: stage,
                  decoration: InputDecoration(labelText: 'مرحله'.tr, border: const OutlineInputBorder()),
                  items: [
                    for (final s in stages)
                      DropdownMenuItem(
                        value: '${s['id']}',
                        child: Text('${s['id']}${(s['label'] ?? '') != '' ? ' — ${s['label']}' : ''}'),
                      ),
                  ],
                  onChanged: (v) => setS(() => stage = v ?? stage),
                ),
                _field(note, 'یادداشت'.tr, lines: 2),
                _field(reason, 'دلیل رد شدن از مرحلهٔ قبلی (فقط در صورت استثنا)'.tr, lines: 2),
              ],
            ),
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('انصراف'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('ثبت درخواست'.tr)),
        ],
      ),
    ),
  );
  if (ok != true || !context.mounted) return false;
  try {
    await api.tool('request_issue', {
      'file_id': fileId,
      'version': ?version,
      'stage_id': stage,
      if (note.text.trim().isNotEmpty) 'note': note.text.trim(),
      if (reason.text.trim().isNotEmpty) 'exception_reason': reason.text.trim(),
    });
    if (context.mounted) toast(context, 'درخواست صدور ثبت شد و منتظر تأیید مدیر پروژه است.'.tr);
    return true;
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
    return false;
  }
}

/// Issues of a project (or of one file): what is waiting, what was approved, and which version is valid for use.
class IssuesPage extends StatefulWidget {
  const IssuesPage({super.key, required this.projectId, this.fileId, required this.canDecide});
  final String projectId;
  final String? fileId;
  final bool canDecide;
  @override
  State<IssuesPage> createState() => _IssuesPageState();
}

class _IssuesPageState extends State<IssuesPage> {
  Future<Map<String, dynamic>>? data;

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() => setState(() {
        data = context.read<Api>().tool(
              'issue_status',
              widget.fileId != null ? {'file_id': widget.fileId} : {'project_id': widget.projectId},
            );
      });

  Future<void> _decide(Map<String, dynamic> i, String decision) async {
    final note = await promptText(
      context,
      decision == 'approved' ? 'تأیید صدور — یادداشت (اختیاری)'.tr : 'رد صدور — دلیل'.tr,
      maxLines: 3,
      ok: decision == 'approved' ? 'تأیید'.tr : 'رد'.tr,
    );
    if (note == null || !mounted) return;
    await _guard(context, () async {
      await context.read<Api>().tool('decide_issue', {'issue_id': i['id'], 'decision': decision, 'note': note});
    });
    if (mounted) _load();
  }

  String _codes(Object? codes) => codes is Map ? codes.entries.map((e) => '${e.key}: ${e.value}').join(' · ') : '';

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text('صدور اسناد'.tr),
        actions: [
          if (widget.fileId != null)
            IconButton(
              icon: const Icon(Icons.add_task),
              tooltip: 'درخواست صدور'.tr,
              onPressed: () async {
                if (await requestIssue(context, projectId: widget.projectId, fileId: widget.fileId!)) _load();
              },
            ),
          IconButton(icon: const Icon(Icons.refresh), onPressed: _load),
        ],
      ),
      body: FutureBuilder<Map<String, dynamic>>(
        future: data,
        builder: (_, s) {
          if (s.hasError) return EmptyHint('${s.error}');
          if (!s.hasData) return const Center(child: CircularProgressIndicator());
          final docs = _maps(s.data!['documents']);
          final issues = _maps(s.data!['issues']);
          if (issues.isEmpty) return EmptyHint('هنوز درخواستی برای صدور ثبت نشده است.'.tr);
          return ListView(
            padding: const EdgeInsets.all(12),
            children: [
              Text('نسخهٔ معتبر برای استفاده'.tr, style: Theme.of(context).textTheme.titleMedium),
              for (final d in docs)
                ListTile(
                  dense: true,
                  leading: Icon(
                    d['latest_is_valid_for_use'] == true ? Icons.verified_outlined : Icons.info_outline,
                    color: d['latest_is_valid_for_use'] == true ? Colors.green : Colors.orange,
                  ),
                  title: Text('${d['doc_code'] ?? d['path']}'),
                  subtitle: Text([
                    d['valid_for_use'] == null
                        ? 'هیچ نسخه‌ای برای استفاده تأیید نشده'.tr
                        : 'معتبر: نسخهٔ {0} ({1})'.trArgs([faDigits((d['valid_for_use'] as Map)['version']), (d['valid_for_use'] as Map)['stage_id']]),
                    'آخرین بارگذاری: نسخهٔ {0}'.trArgs([faDigits(d['latest_version'])]),
                    if ((_i(d['pending']) ?? 0) > 0) '{0} درخواست منتظر'.trArgs([faDigits(d['pending'])]),
                  ].join(' · ')),
                ),
              const Divider(height: 24),
              Text('درخواست‌ها'.tr, style: Theme.of(context).textTheme.titleMedium),
              for (final i in issues)
                Card(
                  child: ListTile(
                    title: Text('${i['doc_code'] ?? i['path']} — ${i['stage_id']} · ${'نسخهٔ {0}'.trArgs([faDigits(i['version_no'])])}'),
                    subtitle: Text([
                      issueStatuses[i['status']] ?? '${i['status']}',
                      _codes(i['codes']),
                      'استاندارد نسخهٔ {0}'.trArgs([faDigits(i['standard_version'])]),
                      '${i['requested_by'] ?? ''} ${jDate(_i(i['created_at']), time: true)}'.trim(),
                      if ((i['exception_reason'] ?? '') != '') 'استثنا: {0}'.trArgs([i['exception_reason']]),
                      if ((i['note'] ?? '') != '') '${i['note']}',
                      if ((i['decision_note'] ?? '') != '') '${i['decision_note']}',
                    ].where((x) => x.isNotEmpty).join('\n')),
                    isThreeLine: true,
                    trailing: i['status'] == 'pending' && widget.canDecide
                        ? Row(
                            mainAxisSize: MainAxisSize.min,
                            children: [
                              IconButton(
                                icon: const Icon(Icons.check_circle_outline, color: Colors.green),
                                tooltip: 'تأیید'.tr,
                                onPressed: () => _decide(i, 'approved'),
                              ),
                              IconButton(
                                icon: const Icon(Icons.cancel_outlined, color: Colors.red),
                                tooltip: 'رد'.tr,
                                onPressed: () => _decide(i, 'rejected'),
                              ),
                            ],
                          )
                        : null,
                  ),
                ),
            ],
          );
        },
      ),
    );
  }
}

/// Replies of one review comment, with a form to answer (owner, due date, close).
Future<void> showCommentReplies(BuildContext context, Map<String, dynamic> comment) async {
  final api = context.read<Api>();
  final body = TextEditingController();
  final owner = TextEditingController();
  final due = TextEditingController();
  bool resolve = false;
  Future<Map<String, dynamic>> load() => api.tool('list_comment_replies', {'comment_id': comment['id']});
  var future = load();
  await showDialog<void>(
    context: context,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, setS) => AlertDialog(
        title: Text('پاسخ به کامنت'.tr),
        content: SizedBox(
          width: 520,
          child: SingleChildScrollView(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              mainAxisSize: MainAxisSize.min,
              children: [
                Text('${comment['body']}', style: Theme.of(ctx).textTheme.bodyLarge),
                const Divider(),
                FutureBuilder<Map<String, dynamic>>(
                  future: future,
                  builder: (_, s) {
                    if (s.hasError) return Text('${s.error}');
                    if (!s.hasData) return const LinearProgressIndicator();
                    final rows = _maps(s.data!['replies']);
                    if (rows.isEmpty) return Text('پاسخی ثبت نشده است.'.tr);
                    return Column(
                      children: [
                        for (final r in rows)
                          ListTile(
                            dense: true,
                            contentPadding: EdgeInsets.zero,
                            title: Text('${r['body']}'),
                            subtitle: Text([
                              '${r['author'] ?? ''}',
                              jDate(_i(r['created_at']), time: true),
                              if ((r['owner'] ?? '') != '') 'مسئول: {0}'.trArgs([r['owner']]),
                              if (r['due_at'] != null) 'موعد: {0}'.trArgs([jDate(_i(r['due_at']))]),
                            ].where((x) => x.isNotEmpty).join(' · ')),
                          ),
                      ],
                    );
                  },
                ),
                _field(body, 'پاسخ'.tr, lines: 2),
                _field(owner, 'مسئول اقدام'.tr),
                _field(due, 'موعد (YYYY-MM-DD)'.tr, ltr: true),
                CheckboxListTile(
                  dense: true,
                  contentPadding: EdgeInsets.zero,
                  value: resolve,
                  title: Text('کامنت بسته شود'.tr),
                  onChanged: (v) => setS(() => resolve = v ?? false),
                ),
              ],
            ),
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: Text('بستن'.tr)),
          FilledButton(
            onPressed: () async {
              if (body.text.trim().isEmpty) return;
              try {
                await api.tool('reply_document_comment', {
                  'comment_id': comment['id'],
                  'body': body.text.trim(),
                  if (owner.text.trim().isNotEmpty) 'owner': owner.text.trim(),
                  if (due.text.trim().isNotEmpty) 'due': due.text.trim(),
                  'resolve': resolve,
                });
                body.clear();
                if (resolve) {
                  if (ctx.mounted) Navigator.pop(ctx);
                } else {
                  setS(() => future = load());
                }
              } on ApiException catch (e) {
                if (ctx.mounted) toast(ctx, e.message);
              }
            },
            child: Text('ثبت پاسخ'.tr),
          ),
        ],
      ),
    ),
  );
}

// ---------------------------------------------------------------------------------------------------------------------
// Letter / document composer
// ---------------------------------------------------------------------------------------------------------------------

/// Make a letter or a document (DOCX or PDF) from fields and the project standard. Missing required fields give a
/// marked draft; nothing is invented.
class ComposePage extends StatefulWidget {
  const ComposePage({super.key, required this.projectId});
  final String projectId;
  @override
  State<ComposePage> createState() => _ComposePageState();
}

class _ComposePageState extends State<ComposePage> {
  String kind = 'letter';
  String format = 'docx';
  String language = '';
  bool busy = false;
  Map<String, dynamic>? result;
  final c = {
    for (final k in ['to', 'subject', 'body', 'cc', 'reference', 'attachments', 'number', 'doc_code', 'title', 'revision', 'sections'])
      k: TextEditingController(),
  };

  Map<String, String> get _fieldLabels => {
        'to': 'گیرنده'.tr,
        'subject': 'موضوع'.tr,
        'body': 'متن'.tr,
        'doc_code': 'کد مدرک'.tr,
        'title': 'عنوان'.tr,
        'sections': 'بخش‌ها'.tr,
      };

  Future<void> _make() async {
    String v(String k) => c[k]!.text.trim();
    final Map<String, dynamic> fields;
    if (kind == 'letter') {
      fields = {
        for (final k in ['to', 'subject', 'body', 'cc', 'reference', 'number'])
          if (v(k).isNotEmpty) k: v(k),
        if (v('attachments').isNotEmpty)
          'attachments': v('attachments').split('\n').map((x) => x.trim()).where((x) => x.isNotEmpty).toList(),
      };
    } else {
      // Sections: a line starting with # opens a new section; the lines after it are its text.
      final sections = <Map<String, String>>[];
      for (final line in c['sections']!.text.split('\n')) {
        if (line.trimLeft().startsWith('#')) {
          sections.add({'heading': line.trimLeft().replaceFirst(RegExp(r'^#+\s*'), ''), 'body': ''});
        } else if (line.trim().isNotEmpty || sections.isNotEmpty) {
          if (sections.isEmpty) sections.add({'heading': '', 'body': ''});
          sections.last['body'] = '${sections.last['body']}${sections.last['body']!.isEmpty ? '' : '\n'}$line';
        }
      }
      fields = {
        for (final k in ['doc_code', 'title', 'revision'])
          if (v(k).isNotEmpty) k: v(k),
        if (sections.isNotEmpty) 'sections': sections,
      };
    }
    setState(() => busy = true);
    await _guard(context, () async {
      final r = await context.read<Api>().tool('generate_document', {
        'project_id': widget.projectId,
        'kind': kind,
        'format': format,
        if (language.isNotEmpty) 'language': language,
        'fields': fields,
      });
      result = r;
    });
    if (mounted) setState(() => busy = false);
  }

  @override
  Widget build(BuildContext context) {
    final r = result;
    return Scaffold(
      appBar: AppBar(title: Text('ساخت نامه و سند'.tr)),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Wrap(
            spacing: 12,
            runSpacing: 8,
            children: [
              SegmentedButton<String>(
                segments: [
                  ButtonSegment(value: 'letter', label: Text('نامه'.tr)),
                  ButtonSegment(value: 'document', label: Text('سند'.tr)),
                ],
                selected: {kind},
                onSelectionChanged: (v) => setState(() => kind = v.first),
              ),
              SegmentedButton<String>(
                segments: const [
                  ButtonSegment(value: 'docx', label: Text('DOCX')),
                  ButtonSegment(value: 'pdf', label: Text('PDF')),
                ],
                selected: {format},
                onSelectionChanged: (v) => setState(() => format = v.first),
              ),
              SegmentedButton<String>(
                segments: [
                  ButtonSegment(value: '', label: Text('زبان استاندارد'.tr)),
                  const ButtonSegment(value: 'fa', label: Text('فارسی')),
                  const ButtonSegment(value: 'en', label: Text('English')),
                ],
                selected: {language},
                onSelectionChanged: (v) => setState(() => language = v.first),
              ),
            ],
          ),
          const SizedBox(height: 8),
          if (kind == 'letter') ...[
            _field(c['to']!, 'گیرنده'.tr),
            _field(c['subject']!, 'موضوع'.tr),
            _field(c['body']!, 'متن'.tr, lines: 6),
            _field(c['cc']!, 'رونوشت'.tr),
            _field(c['reference']!, 'عطف'.tr),
            _field(c['attachments']!, 'پیوست‌ها (هر خط یک مورد)'.tr, lines: 2),
            _field(c['number']!, 'شمارهٔ نامه (خالی = شمارهٔ بعدی طبق استاندارد)'.tr, ltr: true),
          ] else ...[
            _field(c['doc_code']!, 'کد مدرک'.tr, ltr: true),
            _field(c['title']!, 'عنوان'.tr),
            _field(c['revision']!, 'ویرایش'.tr, ltr: true),
            _field(c['sections']!, 'بخش‌ها (خطی که با # شروع شود عنوان بخش است)'.tr, lines: 8),
          ],
          const SizedBox(height: 8),
          FilledButton.icon(
            icon: busy
                ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2))
                : const Icon(Icons.description_outlined),
            label: Text('ساخت فایل'.tr),
            onPressed: busy ? null : _make,
          ),
          if (r != null)
            Card(
              margin: const EdgeInsets.only(top: 16),
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      r['draft'] == true ? 'پیش‌نویس ساخته شد (مقادیر لازم کامل نیست)'.tr : 'فایل ساخته شد'.tr,
                      style: Theme.of(context).textTheme.titleMedium,
                    ),
                    SelectableText('${r['path']}  ·  ${'نسخهٔ {0}'.trArgs([faDigits(r['version'])])}', textDirection: TextDirection.ltr),
                    if (r['number'] != null) Text('شماره: {0}'.trArgs([r['number']])),
                    Text('استاندارد نسخهٔ {0}'.trArgs([faDigits(r['standard_version'])])),
                    if ((r['missing'] as List? ?? const []).isNotEmpty)
                      Text(
                        'مقدار ندارد: {0}'.trArgs([(r['missing'] as List).map((k) => _fieldLabels[k] ?? '$k').join('، '.tr)]),
                        style: TextStyle(color: Theme.of(context).colorScheme.error),
                      ),
                    for (final w in (r['warnings'] as List? ?? const [])) Text('⚠ $w'),
                    const SizedBox(height: 4),
                    Text('فایل در بخش فایل‌های پروژه است.'.tr, style: Theme.of(context).textTheme.bodySmall),
                  ],
                ),
              ),
            ),
        ],
      ),
    );
  }
}

// ---------------------------------------------------------------------------------------------------------------------
// Task contract
// ---------------------------------------------------------------------------------------------------------------------

/// The execution contract of a task: goal, acceptance criteria, steps, constraints, missing inputs and output format.
class TaskContractPage extends StatefulWidget {
  const TaskContractPage({super.key, required this.taskId});
  final String taskId;
  @override
  State<TaskContractPage> createState() => _TaskContractPageState();
}

class _TaskContractPageState extends State<TaskContractPage> {
  bool loading = true;
  int version = 0;
  List<dynamic> sources = [];
  static const _lists = ['acceptance_criteria', 'steps', 'constraints', 'missing_inputs'];
  final c = {
    for (final k in ['goal', ..._lists, 'output_format']) k: TextEditingController(),
  };

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    await _guard(context, () async {
      final r = await context.read<Api>().tool('get_task_contract', {'task_id': widget.taskId});
      version = _i(r['version']) ?? 0;
      final d = r['data'] is Map ? r['data'] as Map : const {};
      c['goal']!.text = '${d['goal'] ?? ''}';
      c['output_format']!.text = '${d['output_format'] ?? ''}';
      for (final k in _lists) {
        c[k]!.text = ((d[k] as List?) ?? const []).join('\n');
      }
      sources = (d['sources'] as List?) ?? [];
    });
    if (mounted) setState(() => loading = false);
  }

  Future<void> _save() async {
    await _guard(context, () async {
      final r = await context.read<Api>().tool('save_task_contract', {
        'task_id': widget.taskId,
        'base_version': version,
        'data': {
          'goal': c['goal']!.text.trim(),
          'output_format': c['output_format']!.text.trim(),
          for (final k in _lists) k: c[k]!.text.split('\n').map((x) => x.trim()).where((x) => x.isNotEmpty).toList(),
          'sources': [
            for (final s in sources)
              if (s is Map) {'file_id': s['file_id'], 'version': s['version']},
          ],
        },
      });
      version = _i(r['version']) ?? version + 1;
      if (mounted) {
        setState(() {});
        toast(context, 'نسخهٔ {0} قرارداد تسک ذخیره شد'.trArgs([faDigits(version)]));
      }
    });
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text('قرارداد اجرای تسک'.tr),
        actions: [if (!loading) IconButton(icon: const Icon(Icons.save), tooltip: 'ذخیره'.tr, onPressed: _save)],
      ),
      body: loading
          ? const Center(child: CircularProgressIndicator())
          : ListView(
              padding: const EdgeInsets.all(16),
              children: [
                Text(
                  version == 0 ? 'هنوز قراردادی برای این تسک نوشته نشده است.'.tr : 'نسخهٔ فعلی: {0}'.trArgs([faDigits(version)]),
                  style: Theme.of(context).textTheme.titleSmall,
                ),
                _field(c['goal']!, 'هدف'.tr, lines: 2),
                _field(c['acceptance_criteria']!, 'معیارهای پذیرش (هر خط یک مورد)'.tr, lines: 3),
                _field(c['steps']!, 'گام‌ها (هر خط یک مورد)'.tr, lines: 3),
                _field(c['constraints']!, 'محدودیت‌ها (هر خط یک مورد)'.tr, lines: 2),
                _field(c['missing_inputs']!, 'ورودی‌هایی که هنوز نیست (هر خط یک مورد)'.tr, lines: 2),
                _field(c['output_format']!, 'قالب خروجی'.tr, lines: 2),
                if (sources.isNotEmpty) ...[
                  const SizedBox(height: 8),
                  Text('منابع'.tr, style: Theme.of(context).textTheme.titleSmall),
                  for (final s in sources)
                    if (s is Map)
                      ListTile(
                        dense: true,
                        leading: const Icon(Icons.attach_file),
                        title: Text('${s['path'] ?? s['file_id']}', textDirection: TextDirection.ltr),
                        subtitle: Text('نسخهٔ {0}'.trArgs([faDigits(s['version'])])),
                      ),
                ],
              ],
            ),
    );
  }
}

// ---------------------------------------------------------------------------------------------------------------------
// Model routing
// ---------------------------------------------------------------------------------------------------------------------

Map<String, String> get _capabilityLabels => {
      'code': 'کدنویسی'.tr,
      'vision': 'تصویر'.tr,
      'tools': 'ابزار'.tr,
      'long_context': 'متن طولانی'.tr,
      'persian': 'فارسی'.tr,
      'reasoning': 'استدلال'.tr,
    };

Map<String, String> get _optionLabels => {'main': 'اصلی'.tr, 'economic': 'اقتصادی'.tr, 'precise': 'دقیق'.tr};

/// Three suggestions (main, economic, precise) for who should do a task. Nothing is assigned or spent.
Future<void> showModelRecommendation(BuildContext context, String taskId) async {
  final api = context.read<Api>();
  bool confidential = false;
  Future<Map<String, dynamic>> load() => api.tool('recommend_task_models', {'task_id': taskId, 'confidential': confidential});
  var future = load();
  await showDialog<void>(
    context: context,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, setS) => AlertDialog(
        title: Text('پیشنهاد مدل برای این تسک'.tr),
        content: SizedBox(
          width: 560,
          child: SingleChildScrollView(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              mainAxisSize: MainAxisSize.min,
              children: [
                SwitchListTile(
                  dense: true,
                  contentPadding: EdgeInsets.zero,
                  value: confidential,
                  title: Text('محرمانه (فقط مدل‌های محلی)'.tr),
                  onChanged: (v) => setS(() {
                    confidential = v;
                    future = load();
                  }),
                ),
                FutureBuilder<Map<String, dynamic>>(
                  future: future,
                  builder: (_, s) {
                    if (s.hasError) return Text('${s.error}');
                    if (s.connectionState != ConnectionState.done) return const LinearProgressIndicator();
                    final r = s.data!;
                    final options = r['options'] is Map ? r['options'] as Map : const {};
                    final excluded = _maps(r['excluded']);
                    final cur = '${r['currency'] ?? ''}';
                    return Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        Text('برآورد توکن: ورودی {0} · خروجی {1}'.trArgs([
                          faDigits((r['estimated_tokens'] as Map?)?['input'] ?? 0),
                          faDigits((r['estimated_tokens'] as Map?)?['output'] ?? 0),
                        ])),
                        for (final k in ['main', 'economic', 'precise'])
                          Card(
                            child: ListTile(
                              title: Text('${_optionLabels[k]}: ${options[k] == null ? '—' : '${(options[k] as Map)['model'] ?? (options[k] as Map)['profile_id']}'}'),
                              subtitle: options[k] == null
                                  ? Text('مدل واجد شرایطی نیست'.tr)
                                  : Text([
                                      '${(options[k] as Map)['agent'] ?? ''}',
                                      'کیفیت {0}'.trArgs([faDigits((options[k] as Map)['quality'])]),
                                      'هزینهٔ تخمینی {0} {1}'.trArgs([faDigits(((options[k] as Map)['estimated_cost'] as num? ?? 0).toStringAsFixed(4)), cur]),
                                    ].where((x) => x.isNotEmpty).join(' · ')),
                            ),
                          ),
                        if (excluded.isNotEmpty) ...[
                          Text('کنار گذاشته‌شده‌ها'.tr, style: Theme.of(ctx).textTheme.titleSmall),
                          for (final e in excluded) Text('• ${e['profile_id'] ?? e['id'] ?? ''}: ${e['reason'] ?? ''}'),
                        ],
                        const SizedBox(height: 8),
                        Text('این فقط پیشنهاد است؛ چیزی واگذار یا خرج نمی‌شود.'.tr, style: Theme.of(ctx).textTheme.bodySmall),
                      ],
                    );
                  },
                ),
              ],
            ),
          ),
        ),
        actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: Text('بستن'.tr))],
      ),
    ),
  );
}

/// Model profiles used for recommendations (admin edits) and token use per model: reported vs estimated.
class ModelRoutingPage extends StatefulWidget {
  const ModelRoutingPage({super.key, required this.isAdmin});
  final bool isAdmin;
  @override
  State<ModelRoutingPage> createState() => _ModelRoutingPageState();
}

class _ModelRoutingPageState extends State<ModelRoutingPage> {
  bool loading = true;
  int version = 0;
  String currency = 'USD';
  List<Map<String, dynamic>> profiles = [];
  List<Map<String, dynamic>> agents = [];
  List<Map<String, dynamic>> usage = [];
  List<String> capabilities = [];

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final api = context.read<Api>();
    await _guard(context, () async {
      final r = await api.tool('model_routing_catalog');
      version = _i(r['version']) ?? 0;
      currency = '${r['currency'] ?? 'USD'}';
      profiles = _maps(r['profiles']);
      capabilities = [for (final x in (r['capabilities'] as List? ?? const [])) '$x'];
      usage = _maps((await api.tool('model_usage'))['models']);
      if (widget.isAdmin) agents = await api.agents();
    });
    if (mounted) setState(() => loading = false);
  }

  Future<void> _save() async {
    await _guard(context, () async {
      final r = await context.read<Api>().tool('save_model_routing_catalog', {
        'base_version': version,
        'currency': currency,
        'profiles': profiles,
      });
      version = _i(r['version']) ?? version + 1;
      profiles = _maps(r['profiles']);
      if (mounted) {
        setState(() {});
        toast(context, 'فهرست مدل‌ها ذخیره شد'.tr);
      }
    });
  }

  Future<void> _edit([int? index]) async {
    final p = index == null ? <String, dynamic>{} : Map<String, dynamic>.from(profiles[index]);
    final id = TextEditingController(text: '${p['id'] ?? ''}');
    final model = TextEditingController(text: '${p['model'] ?? ''}');
    final quality = TextEditingController(text: p['quality'] == null ? '' : '${p['quality']}');
    final evidence = TextEditingController(text: '${p['evidence'] ?? ''}');
    final priceIn = TextEditingController(text: '${p['price_in'] ?? ''}');
    final priceOut = TextEditingController(text: '${p['price_out'] ?? ''}');
    final checked = TextEditingController(text: '${p['price_checked'] ?? ''}');
    int? agentId = _i(p['agent_id']);
    if (!agents.any((a) => _i(a['agent_id'] ?? a['id']) == agentId)) agentId = null;
    String privacy = p['privacy'] == 'local' ? 'local' : 'cloud';
    String latency = ['fast', 'normal', 'slow'].contains(p['latency']) ? p['latency'] as String : 'normal';
    bool paused = p['paused'] == true;
    final caps = {for (final x in (p['capabilities'] as List? ?? const [])) '$x'};
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setS) => AlertDialog(
          title: Text(index == null ? 'مدل جدید'.tr : 'ویرایش مدل'.tr),
          content: SizedBox(
            width: 520,
            child: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  _field(id, 'شناسه'.tr, ltr: true),
                  DropdownButtonFormField<int>(
                    initialValue: agentId,
                    decoration: InputDecoration(labelText: 'اتصال هوش مصنوعی'.tr, border: const OutlineInputBorder()),
                    items: [
                      for (final a in agents)
                        DropdownMenuItem(value: _i(a['agent_id'] ?? a['id']), child: Text('${a['name'] ?? a['agent_id']}')),
                    ],
                    onChanged: (v) => setS(() => agentId = v),
                  ),
                  _field(model, 'نام دقیق مدل'.tr, ltr: true),
                  _field(quality, 'کیفیت (۰ تا ۱۰۰؛ خالی = ارزیابی نشده)'.tr, ltr: true),
                  _field(evidence, 'شاهد ارزیابی (چه چیزی و کی آزمایش شد)'.tr, lines: 2),
                  Wrap(
                    spacing: 6,
                    children: [
                      for (final cap in capabilities)
                        FilterChip(
                          label: Text(_capabilityLabels[cap] ?? cap),
                          selected: caps.contains(cap),
                          onSelected: (v) => setS(() => v ? caps.add(cap) : caps.remove(cap)),
                        ),
                    ],
                  ),
                  Row(
                    children: [
                      Expanded(child: _field(priceIn, 'قیمت ورودی (هر میلیون توکن)'.tr, ltr: true)),
                      const SizedBox(width: 8),
                      Expanded(child: _field(priceOut, 'قیمت خروجی (هر میلیون توکن)'.tr, ltr: true)),
                    ],
                  ),
                  _field(checked, 'تاریخ بررسی قیمت (YYYY-MM-DD)'.tr, ltr: true),
                  Row(
                    children: [
                      Expanded(
                        child: DropdownButtonFormField<String>(
                          initialValue: privacy,
                          decoration: InputDecoration(labelText: 'محل اجرا'.tr, border: const OutlineInputBorder()),
                          items: [
                            DropdownMenuItem(value: 'cloud', child: Text('ابری'.tr)),
                            DropdownMenuItem(value: 'local', child: Text('محلی'.tr)),
                          ],
                          onChanged: (v) => setS(() => privacy = v ?? 'cloud'),
                        ),
                      ),
                      const SizedBox(width: 8),
                      Expanded(
                        child: DropdownButtonFormField<String>(
                          initialValue: latency,
                          decoration: InputDecoration(labelText: 'سرعت'.tr, border: const OutlineInputBorder()),
                          items: [
                            DropdownMenuItem(value: 'fast', child: Text('سریع'.tr)),
                            DropdownMenuItem(value: 'normal', child: Text('معمولی'.tr)),
                            DropdownMenuItem(value: 'slow', child: Text('کند'.tr)),
                          ],
                          onChanged: (v) => setS(() => latency = v ?? 'normal'),
                        ),
                      ),
                    ],
                  ),
                  SwitchListTile(
                    dense: true,
                    contentPadding: EdgeInsets.zero,
                    value: paused,
                    title: Text('موقتاً کنار گذاشته شود'.tr),
                    onChanged: (v) => setS(() => paused = v),
                  ),
                ],
              ),
            ),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('انصراف'.tr)),
            FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('تأیید'.tr)),
          ],
        ),
      ),
    );
    if (ok != true) return;
    final out = {
      'id': id.text.trim(),
      'agent_id': agentId,
      'model': model.text.trim(),
      'quality': num.tryParse(L10n.latinDigits(quality.text.trim())),
      'evidence': evidence.text.trim(),
      'capabilities': caps.toList(),
      'privacy': privacy,
      'price_in': num.tryParse(L10n.latinDigits(priceIn.text.trim())),
      'price_out': num.tryParse(L10n.latinDigits(priceOut.text.trim())),
      'price_checked': checked.text.trim(),
      'latency': latency,
      'paused': paused,
    };
    setState(() => index == null ? profiles.add(out) : profiles[index] = out);
    await _save();
    if (mounted) await _load();
  }

  @override
  Widget build(BuildContext context) {
    final admin = widget.isAdmin;
    return Scaffold(
      appBar: AppBar(title: Text('مسیریابی مدل‌ها'.tr)),
      floatingActionButton: admin && !loading
          ? FloatingActionButton(onPressed: _edit, tooltip: 'مدل جدید'.tr, child: const Icon(Icons.add))
          : null,
      body: loading
          ? const Center(child: CircularProgressIndicator())
          : ListView(
              padding: const EdgeInsets.all(12),
              children: [
                Text('فهرست مدل‌ها (نسخهٔ {0})'.trArgs([faDigits(version)]), style: Theme.of(context).textTheme.titleMedium),
                Text('فقط مدل‌های ارزیابی‌شده و مجاز در پیشنهادها می‌آیند. قیمت‌ها برای هر میلیون توکن است.'.tr,
                    style: Theme.of(context).textTheme.bodySmall),
                if (profiles.isEmpty) Padding(padding: const EdgeInsets.all(16), child: Text('هنوز مدلی ثبت نشده است.'.tr)),
                for (var n = 0; n < profiles.length; n++)
                  Card(
                    child: ListTile(
                      title: Text('${profiles[n]['model'] ?? ''} (${profiles[n]['id']})', textDirection: TextDirection.ltr),
                      subtitle: Text([
                        profiles[n]['quality'] == null ? 'ارزیابی نشده'.tr : 'کیفیت {0}'.trArgs([faDigits(profiles[n]['quality'])]),
                        profiles[n]['privacy'] == 'local' ? 'محلی'.tr : 'ابری'.tr,
                        '${faDigits(profiles[n]['price_in'])} / ${faDigits(profiles[n]['price_out'])} $currency',
                        if ((profiles[n]['price_checked'] ?? '') != '') 'بررسی قیمت: {0}'.trArgs([profiles[n]['price_checked']]),
                        if (profiles[n]['paused'] == true) 'کنار گذاشته'.tr,
                        ((profiles[n]['capabilities'] as List?) ?? const []).map((x) => _capabilityLabels[x] ?? '$x').join('، '.tr),
                      ].where((x) => x.isNotEmpty).join(' · ')),
                      onTap: admin ? () => _edit(n) : null,
                      trailing: admin
                          ? IconButton(
                              icon: const Icon(Icons.delete_outline),
                              onPressed: () async {
                                if (!await confirm(context, 'این مدل از فهرست حذف شود؟'.tr)) return;
                                setState(() => profiles.removeAt(n));
                                await _save();
                              },
                            )
                          : null,
                    ),
                  ),
                const Divider(height: 32),
                Text('مصرف توکن ۳۰ روز اخیر'.tr, style: Theme.of(context).textTheme.titleMedium),
                Text('گزارش‌شده = عددی که خود مدل فرستاده؛ تخمینی = شمارش سرور از فراخوانی ابزارها.'.tr,
                    style: Theme.of(context).textTheme.bodySmall),
                if (usage.isEmpty) Padding(padding: const EdgeInsets.all(16), child: Text('مصرفی ثبت نشده است.'.tr)),
                for (final u in usage)
                  ListTile(
                    dense: true,
                    title: Text('${u['model']}', textDirection: TextDirection.ltr),
                    subtitle: Text([
                      'گزارش‌شده: {0} / {1}'.trArgs([faDigits((u['reported'] as Map)['input']), faDigits((u['reported'] as Map)['output'])]),
                      'تخمینی: {0} / {1}'.trArgs([faDigits((u['estimated'] as Map)['input']), faDigits((u['estimated'] as Map)['output'])]),
                    ].join(' · ')),
                  ),
              ],
            ),
    );
  }
}
