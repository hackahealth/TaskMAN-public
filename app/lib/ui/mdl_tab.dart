import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../models.dart';
import '../save_file.dart';
import '../store.dart';
import 'common.dart';
import 'contracts_page.dart' show contractDay;
import 'doc_register_page.dart';
import 'files_tab.dart';
import 'insights.dart';
import '../l10n.dart';

int? _i(Object? v) => v is num ? v.toInt() : int.tryParse('${v ?? ''}');

/// MDL (latest state of every document) and MDR (every event of every document) of a project.
class MdlTab extends StatefulWidget {
  const MdlTab(this.p, {super.key});
  final Project p;
  @override
  State<MdlTab> createState() => _MdlTabState();
}

class _MdlTabState extends State<MdlTab> {
  bool mdr = false;
  String? status;
  String? discipline;
  final search = TextEditingController();
  int mdrLimit = 100;
  Future<Map<String, dynamic>>? data;
  bool selecting = false;
  final selected = <String, Map<String, dynamic>>{};

  Api get api => context.read<Api>();

  @override
  void initState() {
    super.initState();
    _reload();
  }

  void _reload() => setState(() { data = mdr
      ? api.tool('get_mdr', {'project_id': widget.p.id, 'limit': mdrLimit})
      : getMdlAll(api, {'project_id': widget.p.id, if (status != null) 'status': status, if (discipline != null) 'discipline': discipline}); });

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      floatingActionButton: mdr
          ? null
          : FloatingActionButton.small(
              heroTag: 'mdl',
              tooltip: 'افزودن مدرک برنامه‌ریزی‌شده به MDL'.tr,
              onPressed: _plan,
              child: const Icon(Icons.playlist_add),
            ),
      body: Column(children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(8, 6, 8, 0),
          child: Wrap(spacing: 8, runSpacing: 6, crossAxisAlignment: WrapCrossAlignment.center, children: [
            SegmentedButton<bool>(
              segments: [
                ButtonSegment(value: false, label: Text('MDL — آخرین وضعیت'.tr), icon: Icon(Icons.table_rows_outlined)),
                ButtonSegment(value: true, label: Text('MDR — تاریخچه'.tr), icon: Icon(Icons.timeline)),
              ],
              selected: {mdr},
              showSelectedIcon: false,
              onSelectionChanged: (v) {
                mdr = v.first;
                _reload();
              },
            ),
            if (!mdr)
              DropdownButton<String?>(
                value: status,
                hint: Text('همهٔ وضعیت‌ها'.tr),
                items: [
                  DropdownMenuItem(value: null, child: Text('همهٔ وضعیت‌ها'.tr)),
                  for (final e in docStatuses.entries) DropdownMenuItem(value: e.key, child: Text(e.value)),
                ],
                onChanged: (v) {
                  status = v;
                  _reload();
                },
              ),
            if (!mdr)
              SizedBox(
                width: 220,
                child: TextField(
                  controller: search,
                  decoration: InputDecoration(isDense: true, prefixIcon: Icon(Icons.search), hintText: 'کد، عنوان، دیسیپلین'.tr),
                  onChanged: (_) => setState(() {}),
                ),
              ),
            IconButton(tooltip: 'تازه‌سازی'.tr, icon: const Icon(Icons.refresh), onPressed: _reload),
            if (!mdr)
              TextButton.icon(icon: const Icon(Icons.download), label: Text('خروجی Excel (CSV)'.tr), onPressed: _csv),
            if (!mdr)
              FilterChip(
                avatar: const Icon(Icons.send_outlined, size: 18),
                label: Text(selecting ? 'انتخاب برای ترنسمیتال ({0})'.trArgs([faDigits(selected.length)]) : 'ترنسمیتال'.tr),
                selected: selecting,
                onSelected: (v) => setState(() {
                  selecting = v;
                  selected.clear();
                }),
              ),
            if (!mdr && context.read<AppState>().canEditProject(widget.p.id))
              PopupMenuButton<String>(
                icon: const Icon(Icons.more_vert),
                tooltip: 'بیشتر'.tr,
                onSelected: (v) async {
                  final manager = context.read<AppState>().canManageProject(widget.p.id);
                  v == 'import' ? await DocListImportPage.pick(context, widget.p.id) : await clientNumbering(context, widget.p.id, manager: manager);
                  if (mounted) _reload();
                },
                itemBuilder: (_) => [
                  PopupMenuItem(value: 'import', child: Text('ورود فهرست مدارک از Excel'.tr)),
                  PopupMenuItem(value: 'client', child: Text('شماره‌گذاری اسناد کارفرما'.tr)),
                ],
              ),
            if (selecting && selected.isNotEmpty)
              FilledButton.icon(
                icon: const Icon(Icons.outbox),
                label: Text('ساخت ترنسمیتال {0} مدرک'.trArgs([faDigits(selected.length)])),
                onPressed: () async {
                  await createTransmittal(context, widget.p, selected.values.toList());
                  setState(() {
                    selecting = false;
                    selected.clear();
                  });
                  _reload();
                },
              ),
          ]),
        ),
        Expanded(
          child: FutureBuilder<Map<String, dynamic>>(
            future: data,
            builder: (_, s) {
              if (s.hasError) return EmptyHint('دریافت از سرور ممکن نشد: {0}'.trArgs([s.error]), icon: Icons.cloud_off);
              if (!s.hasData) return const Center(child: CircularProgressIndicator());
              return mdr ? _mdrView(s.data!) : _mdlView(s.data!);
            },
          ),
        ),
      ]),
    );
  }

  Widget _mdlView(Map<String, dynamic> d) {
    final q = search.text.trim().toLowerCase();
    final docs = (d['documents'] as List).cast<Map<String, dynamic>>().where((x) {
      if (q.isEmpty) return true;
      return [x['doc_code'], x['client_doc_code'], x['doc_title'], x['discipline'], x['path']]
          .whereType<String>()
          .any((v) => v.toLowerCase().contains(q));
    }).toList();
    final byStatus = (d['by_status'] as Map?)?.cast<String, dynamic>() ?? {};
    final labels = (d['signer_labels'] as Map?)?.cast<String, dynamic>() ?? {};
    if (docs.isEmpty && q.isEmpty) {
      return EmptyHint(
          ('هنوز مدرکی در MDL نیست.\nفایل‌های مدرک/نقشه/گزارش/محاسبات خودکار اینجا می‌آیند؛ برای هر کدام از «دسته و مشخصات» کد، ریویژن و وضعیت بدهید.\n' 'مدارکی که هنوز فایل ندارند را با دکمهٔ + برنامه‌ریزی کنید.').tr,
          icon: Icons.table_rows_outlined);
    }
    final now = DateTime.now().millisecondsSinceEpoch;
    return ListView(padding: const EdgeInsets.only(bottom: 80), children: [
      Padding(
        padding: const EdgeInsets.all(8),
        child: Wrap(spacing: 6, runSpacing: 4, children: [
          Chip(label: Text('کل: {0}'.trArgs([faDigits(d['count'])]))),
          for (final e in byStatus.entries) Chip(label: Text('${docStatuses[e.key] ?? 'بدون وضعیت'.tr}: ${faDigits(e.value)}')),
          if ((_i(d['late']) ?? 0) > 0)
            Chip(avatar: const Icon(Icons.warning_amber, color: Colors.red, size: 18), label: Text('عقب از برنامه: {0}'.trArgs([faDigits(d['late'])]))),
          if ((_i(d['needs_review']) ?? 0) > 0)
            Chip(
                avatar: Icon(Icons.sync_problem, color: Colors.orange.shade800, size: 18),
                label: Text('نیاز به بازنگری (سند مبنا تغییر کرده): {0}'.trArgs([faDigits(d['needs_review'])]))),
          if ((_i(d['tokens']) ?? 0) > 0)
            Chip(avatar: const Icon(Icons.token_outlined, size: 18), label: Text('توکن: {0}'.trArgs([tokens(d['tokens'])]))),
        ]),
      ),
      SingleChildScrollView(
        scrollDirection: Axis.horizontal,
        child: DataTable(
          showCheckboxColumn: selecting,
          columnSpacing: 18,
          headingRowHeight: 40,
          dataRowMinHeight: 44,
          dataRowMaxHeight: 64,
          columns: [
            DataColumn(label: Text('کد'.tr)),
            DataColumn(label: Text('عنوان'.tr)),
            DataColumn(label: Text('کد کارفرما'.tr)),
            DataColumn(label: Text('دیسیپلین'.tr)),
            DataColumn(label: Text('Rev')),
            DataColumn(label: Text('وضعیت'.tr)),
            DataColumn(label: Text('پاسخ کارفرما'.tr)),
            DataColumn(label: Text('نسخه'.tr), numeric: true),
            DataColumn(label: Text('برنامه'.tr)),
            DataColumn(label: Text('اولین ارسال'.tr)),
            DataColumn(label: Text('آخرین ارسال'.tr)),
            DataColumn(label: Text('ترنسمیتال'.tr)),
            DataColumn(label: Text('کامنت باز'.tr), numeric: true),
            DataColumn(label: Text('${labels['author'] ?? 'تهیه‌کننده'.tr}')),
            DataColumn(label: Text('${labels['reviewer'] ?? 'کنترل‌کننده'.tr}')),
            DataColumn(label: Text('${labels['approver'] ?? 'تأییدکننده'.tr}')),
            DataColumn(label: Text('توکن'.tr), numeric: true),
            DataColumn(label: Text('آخرین رویداد'.tr)),
          ],
          rows: [
            for (final x in docs)
              DataRow(
                color: WidgetStatePropertyAll(x['late'] == true
                    ? Colors.red.withValues(alpha: 0.08)
                    : (x['needs_review'] == true ? Colors.orange.withValues(alpha: 0.10) : null)),
                selected: selected.containsKey(x['id']),
                onSelectChanged: (v) {
                  if (!selecting) {
                    _openDoc(x);
                  } else if (x['planned_only'] == true) {
                    toast(context, 'این مدرک هنوز فایلی ندارد'.tr);
                  } else {
                    setState(() => v == true ? selected[x['id'] as String] = x : selected.remove(x['id']));
                  }
                },
                cells: [
                  DataCell(Row(mainAxisSize: MainAxisSize.min, children: [
                    if (x['needs_review'] == true)
                      Padding(
                        padding: const EdgeInsetsDirectional.only(end: 4),
                        child: Tooltip(
                            message: (x['needs_review_reason'] ?? 'سند مبنا تغییر کرده؛ بازنگری لازم است'.tr) as String,
                            child: Icon(Icons.sync_problem, size: 18, color: Colors.orange.shade800)),
                      ),
                    Text(x['doc_code'] ?? '—', textDirection: TextDirection.ltr),
                  ])),
                  DataCell(ConstrainedBox(
                      constraints: const BoxConstraints(maxWidth: 260),
                      child: Text(x['doc_title'] ?? (x['path'] as String).split('/').last, maxLines: 2, overflow: TextOverflow.ellipsis))),
                  DataCell(Text(x['client_doc_code'] ?? '', textDirection: TextDirection.ltr)),
                  DataCell(Text(x['discipline'] ?? '')),
                  DataCell(Text(x['revision'] ?? '—', textDirection: TextDirection.ltr)),
                  DataCell(_statusChip(x)),
                  DataCell(_reply(x['last_issue'] as Map?), onTap: () => _register(x)),
                  DataCell(Text(x['planned_only'] == true ? '—' : faDigits(x['version_no']))),
                  DataCell(Text(x['planned_at'] == null ? '' : jDate(contractDay(x['planned_at'])),
                      style: TextStyle(color: x['late'] == true ? Colors.red : null))),
                  DataCell(Text(x['first_issued_at'] == null ? '' : jDate(_i(x['first_issued_at'])))),
                  DataCell(Text(x['last_issued_at'] == null ? '' : jDate(_i(x['last_issued_at'])))),
                  DataCell(Text(x['last_transmittal'] ?? '', textDirection: TextDirection.ltr)),
                  DataCell(Text(faDigits(x['open_comments'] ?? 0),
                      style: TextStyle(color: (_i(x['open_comments']) ?? 0) > 0 ? Colors.orange.shade800 : null))),
                  for (final role in ['author', 'reviewer', 'approver'])
                    DataCell(Text('${((x['signers'] ?? {}) as Map)[role] ?? ''}')),
                  DataCell(Text((_i(x['tokens']) ?? 0) == 0 ? '' : tokens(x['tokens']))),
                  DataCell(_lastEvent(x['last_event'] as Map<String, dynamic>?, now)),
                ],
              ),
          ],
        ),
      ),
    ]);
  }

  Widget _statusChip(Map<String, dynamic> x) {
    final s = x['doc_status'] as String?;
    final c = switch (s) {
      'approved' => Colors.green,
      'rejected' => Colors.red,
      'commented' => Colors.orange,
      'for_review' || 'issued' => Colors.blue,
      'superseded' => Colors.grey,
      _ => Colors.blueGrey,
    };
    return Text(docStatuses[s] ?? (s ?? '—'), style: TextStyle(color: c, fontWeight: FontWeight.w600));
  }

  Widget _reply(Map? i) {
    if (i == null) return const Text('—');
    final late = i['reply_overdue'] == true;
    return Text(
      i['review_code'] != null
          ? '${i['review_code']} · ${issuePurposes[i['purpose']] ?? ''}'
          : '${issuePurposes[i['purpose']] ?? ''}${late ? '\n${'مهلت پاسخ گذشته'.tr}' : i['waiting'] == true ? '\n${'در انتظار پاسخ'.tr}' : ''}',
      style: TextStyle(color: late ? Colors.red : i['review_code'] == null ? null : reviewColor(i['review_effect'])),
    );
  }

  Future<void> _register(Map<String, dynamic> x) async {
    final edit = context.read<AppState>().canEditProject(widget.p.id);
    await Navigator.push(context, MaterialPageRoute<void>(builder: (_) => DocRegisterPage(projectId: widget.p.id, fileId: '${x['id']}', canEdit: edit)));
    if (mounted) _reload();
  }

  Widget _lastEvent(Map<String, dynamic>? e, int now) {
    if (e == null) return const Text('');
    final ev = e['event'] as String;
    return Text(
      '${docEvents[ev] ?? ev}${ev == 'status' ? ': ${docEventValue(ev, e['to_value'])}' : ''}\n${e['author'] ?? ''} · ${relTime(_i(e['created_at']))}',
      style: Theme.of(context).textTheme.bodySmall,
    );
  }

  Widget _mdrView(Map<String, dynamic> d) {
    final events = (d['events'] as List).cast<Map<String, dynamic>>();
    if (events.isEmpty) return EmptyHint('هنوز رویدادی برای مدارک ثبت نشده.'.tr, icon: Icons.timeline);
    final more = d['has_more'] == true;
    return ListView.separated(
      padding: const EdgeInsets.only(bottom: 40),
      itemCount: events.length + (more ? 1 : 0),
      separatorBuilder: (_, _) => const Divider(height: 1),
      itemBuilder: (_, i) {
        if (i == events.length) {
          return Center(
            child: TextButton.icon(
              onPressed: () {
                mdrLimit += 100;
                _reload();
              },
              icon: const Icon(Icons.expand_more),
              label: Text('بیشتر'.tr),
            ),
          );
        }
        final e = events[i];
        return docEventTile(context, e, onTap: () => showDocumentDetail(context, e['file_id'] as String).then((_) => _reload()));
      },
    );
  }

  Future<void> _openDoc(Map<String, dynamic> x) async {
    if (x['planned_only'] == true) {
      final r = await api.tool('get_mdr', {'file_id': x['id']});
      if (!mounted) return;
      await showDialog(
        context: context,
        builder: (ctx) => AlertDialog(
          title: Text('${x['doc_code']} — ${x['doc_title'] ?? ''}'),
          content: SizedBox(
            width: 600,
            child: ListView(shrinkWrap: true, children: [
              Text('این مدرک برنامه‌ریزی شده ولی هنوز فایلی ندارد. وقتی به یک فایل همین کد داخلی داده شود، این ردیف و تاریخچه‌اش به آن فایل منتقل می‌شود.'.tr),
              for (final e in (r['events'] as List).cast<Map<String, dynamic>>()) docEventTile(ctx, e, showDoc: false),
            ]),
          ),
          actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: Text('بستن'.tr))],
        ),
      );
    } else {
      await showDocumentDetail(context, x['id'] as String);
    }
    _reload();
  }

  Future<void> _plan() async {
    final code = TextEditingController();
    final title = TextEditingController();
    final client = TextEditingController();
    final disc = TextEditingController();
    var cat = 'document';
    int? planned;
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text('مدرک برنامه‌ریزی‌شده (MDL)'.tr),
          content: SizedBox(
            width: 440,
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              TextField(controller: code, textDirection: TextDirection.ltr, decoration: InputDecoration(labelText: 'کد داخلی *'.tr)),
              TextField(controller: title, decoration: InputDecoration(labelText: 'عنوان'.tr)),
              TextField(controller: client, textDirection: TextDirection.ltr, decoration: InputDecoration(labelText: 'کد کارفرما'.tr)),
              TextField(controller: disc, decoration: InputDecoration(labelText: 'دیسیپلین'.tr)),
              DropdownButtonFormField<String>(
                initialValue: cat,
                decoration: InputDecoration(labelText: 'نوع'.tr),
                items: [
                  for (final c in ['document', 'drawing', 'report', 'calculation', 'datasheet'])
                    DropdownMenuItem(value: c, child: Text(docCategories[c]!)),
                ],
                onChanged: (v) => set(() => cat = v ?? cat),
              ),
              ListTile(
                contentPadding: EdgeInsets.zero,
                leading: const Icon(Icons.event),
                title: Text('تاریخ برنامه‌ای ارسال'.tr),
                subtitle: Text(planned == null ? '—' : jDate(planned)),
                onTap: () async {
                  final d = await showDatePicker(context: ctx, firstDate: DateTime(2000), lastDate: DateTime(2100), initialDate: DateTime.now());
                  set(() => planned = d?.millisecondsSinceEpoch ?? planned);
                },
              ),
            ]),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('انصراف'.tr)),
            FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('افزودن'.tr)),
          ],
        ),
      ),
    );
    if (ok != true || code.text.trim().isEmpty) return;
    try {
      await api.tool('plan_document', {
        'project_id': widget.p.id,
        'doc_code': code.text.trim(),
        'doc_title': title.text.trim(),
        'client_doc_code': client.text.trim(),
        'discipline': disc.text.trim(),
        'category': cat,
        'planned_at': planned,
      });
      _reload();
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
  }

  Future<void> _csv() async {
    try {
      final bytes = await api.download('/api/projects/${widget.p.id}/mdl.csv');
      final where = await saveBytes(bytes, 'MDL-${widget.p.code ?? widget.p.name}.csv');
      if (mounted && !kIsWeb) toast(context, 'ذخیره شد: {0}'.trArgs([where]));
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
  }
}
