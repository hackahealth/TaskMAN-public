import 'dart:math';

import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../models.dart';
import '../save_file.dart';
import 'admin_pages.dart';
import 'common.dart';
import 'contracts_page.dart' show ContractDateField, contractDayText;
import 'files_tab.dart';
import 'task_page.dart';
import '../l10n.dart';

int? _i(Object? v) => v is num ? v.toInt() : int.tryParse('${v ?? ''}');

/// 1234567 → «۱٫۲M», 12500 → «۱۲٫۵K».
String tokensLabel(Object? v) => tokens(v);

String tokens(Object? v) {
  final n = _i(v) ?? 0;
  if (n >= 1000000) return faDigits('${(n / 1000000).toStringAsFixed(n >= 10000000 ? 0 : 1)}M');
  if (n >= 1000) return faDigits('${(n / 1000).toStringAsFixed(n >= 100000 ? 0 : 1)}K');
  return faDigits(n);
}

/// Tokens the AIs spent on this project (reported by the models with their work) — on the project's front page.
class TokenUsageCard extends StatefulWidget {
  const TokenUsageCard(this.p, {super.key});
  final Project p;
  @override
  State<TokenUsageCard> createState() => _TokenUsageCardState();
}

class _TokenUsageCardState extends State<TokenUsageCard> {
  Map<String, dynamic>? u;

  @override
  void initState() {
    super.initState();
    context.read<Api>().tool('get_token_usage', {'project_id': widget.p.id}).then((r) {
      if (mounted) setState(() => u = r);
    }).catchError((_) {});
  }

  @override
  Widget build(BuildContext context) {
    final tt = Theme.of(context).textTheme;
    final models = ((u?['by_model'] ?? []) as List).cast<Map<String, dynamic>>();
    return Card(
      child: InkWell(
        onTap: u == null
            ? null
            : () => Navigator.push(context, MaterialPageRoute(builder: (_) => TokenUsagePage(p: widget.p, data: u!))),
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Row(children: [
            const Icon(Icons.token_outlined),
            const SizedBox(width: 10),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text('توکن مصرفی این پروژه'.tr, style: tt.titleSmall),
                Text(
                  u == null
                      ? '…'
                      : [
                          'ورودی {0} · خروجی {1}'.trArgs([tokens(u!['input_tokens']), tokens(u!['output_tokens'])]),
                          if (models.isNotEmpty) 'بیشترین: {0}'.trArgs([models.first['model']]),
                          if (((u!['estimated'] ?? 0) as num) > 0)
                            '{0} تخمینی (از متن ردوبدل‌شده؛ حداقل مصرف)'.trArgs([((u!['estimated'] as num) >= (u!['total'] as num)) ? 'همه'.tr : tokens(u!['estimated'])]),
                        ].join(' · '),
                  style: tt.bodySmall,
                ),
              ]),
            ),
            Text(u == null ? '' : tokens(u!['total']), style: tt.headlineSmall),
            const Icon(Icons.chevron_left),
          ]),
        ),
      ),
    );
  }
}

class TokenUsagePage extends StatelessWidget {
  const TokenUsagePage({super.key, required this.p, required this.data});
  final Project p;
  final Map<String, dynamic> data;

  @override
  Widget build(BuildContext context) {
    List<Map<String, dynamic>> l(String k) => ((data[k] ?? []) as List).cast<Map<String, dynamic>>();
    final days = l('per_day');
    final maxDay = days.fold<int>(1, (m, d) => max(m, _i(d['total']) ?? 0));
    final cs = Theme.of(context).colorScheme;
    Widget rows(String title, List<Map<String, dynamic>> r, String Function(Map<String, dynamic>) label, {void Function(Map<String, dynamic>)? onTap}) =>
        Card(
          child: Padding(
            padding: const EdgeInsets.all(8),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Padding(padding: const EdgeInsets.all(8), child: Text(title, style: Theme.of(context).textTheme.titleMedium)),
              if (r.isEmpty) const Padding(padding: EdgeInsets.all(8), child: Text('—')),
              for (final x in r)
                ListTile(
                  dense: true,
                  title: Text(label(x)),
                  subtitle: Text('ورودی {0} · خروجی {1}'.trArgs([tokens(x['input_tokens']), tokens(x['output_tokens'])])),
                  trailing: Text(tokens(x['total']), style: Theme.of(context).textTheme.titleMedium),
                  onTap: onTap == null ? null : () => onTap(x),
                ),
            ]),
          ),
        );
    return Scaffold(
      appBar: AppBar(title: Text('توکن‌های {0}'.trArgs([p.name]))),
      body: ListView(padding: const EdgeInsets.all(12), children: [
        Card(
          child: ListTile(
            leading: const Icon(Icons.token_outlined),
            title: Text('جمع: {0} توکن'.trArgs([faDigits(data['total'])])),
            subtitle: Text(('ورودی {0} · خروجی {1} · ' '{2} گزارش\nهر مدل با کاری که انجام می‌دهد تعداد توکن‌هایش را گزارش می‌کند.').trArgs([faDigits(data['input_tokens']), faDigits(data['output_tokens']), faDigits(data['records'])])),
            isThreeLine: true,
          ),
        ),
        if (days.isNotEmpty)
          Card(
            child: Padding(
              padding: const EdgeInsets.all(12),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text('۳۰ روز اخیر'.tr, style: Theme.of(context).textTheme.titleMedium),
                const SizedBox(height: 8),
                SizedBox(
                  height: 120,
                  child: Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
                    for (final d in days)
                      Expanded(
                        child: Tooltip(
                          message: '${d['day']}: ${faDigits(d['total'])}',
                          child: Container(
                            margin: const EdgeInsets.symmetric(horizontal: 1),
                            height: max(2, 110 * (_i(d['total']) ?? 0) / maxDay),
                            decoration: BoxDecoration(color: cs.primary, borderRadius: const BorderRadius.vertical(top: Radius.circular(3))),
                          ),
                        ),
                      ),
                  ]),
                ),
              ]),
            ),
          ),
        rows('به تفکیک مدل'.tr, l('by_model'), (x) => '${x['model']}'),
        rows('به تفکیک هوش مصنوعی'.tr, l('by_agent'), (x) => '${x['agent']}'),
        rows('پرمصرف‌ترین اسناد'.tr, l('top_documents'),
            (x) => [x['doc_code'], x['doc_title'] ?? (x['path'] as String?)?.split('/').last].whereType<String>().join(' — '),
            onTap: (x) => showDocumentDetail(context, x['file_id'] as String)),
        rows('پرمصرف‌ترین تسک‌ها'.tr, l('top_tasks'), (x) => '${x['title']}',
            onTap: (x) => Navigator.push(context, MaterialPageRoute(builder: (_) => TaskPage(taskId: x['task_id'] as String)))),
      ]),
    );
  }
}

/// Shortcuts on the project's front page.
class ProjectInsightButtons extends StatelessWidget {
  const ProjectInsightButtons(this.p, {super.key});
  final Project p;

  @override
  Widget build(BuildContext context) {
    void go(Widget w) => Navigator.push(context, MaterialPageRoute(builder: (_) => w));
    return Wrap(spacing: 8, runSpacing: 8, children: [
      ActionChip(avatar: const Icon(Icons.question_answer_outlined, size: 18), label: Text('بپرس از پروژه'.tr), onPressed: () => go(AskProjectPage(p: p))),
      ActionChip(avatar: const Icon(Icons.show_chart, size: 18), label: Text('پیشرفت و پیش‌بینی (S-curve)'.tr), onPressed: () => go(ForecastPage(p: p))),
      ActionChip(avatar: const Icon(Icons.handshake_outlined, size: 18), label: Text('تعهدات'.tr), onPressed: () => go(CommitmentsPage(p: p))),
      ActionChip(avatar: const Icon(Icons.send_outlined, size: 18), label: Text('ترنسمیتال‌ها'.tr), onPressed: () => go(TransmittalsPage(p: p))),
      ActionChip(avatar: const Icon(Icons.summarize_outlined, size: 18), label: Text('گزارش امروز'.tr), onPressed: () => go(DigestPage(projectId: p.id))),
    ]);
  }
}

// ======================================================================= ask the project

class AskProjectPage extends StatefulWidget {
  const AskProjectPage({super.key, this.p});
  final Project? p;
  @override
  State<AskProjectPage> createState() => _AskProjectPageState();
}

class _AskProjectPageState extends State<AskProjectPage> {
  final q = TextEditingController();
  Map<String, dynamic>? r;
  bool busy = false;
  Api get api => context.read<Api>();

  Future<void> _ask() async {
    if (q.text.trim().isEmpty) return;
    setState(() => busy = true);
    try {
      final res = await api.tool('ask_project', {'question': q.text.trim(), if (widget.p != null) 'project_id': widget.p!.id});
      setState(() => r = res);
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _askAi() async {
    if (q.text.trim().isEmpty || widget.p == null) return;
    try {
      final res = await api.tool('ask_project_ai', {'question': q.text.trim(), 'project_id': widget.p!.id});
      if (!mounted) return;
      toast(context, 'سؤال به هوش مصنوعی سپرده شد؛ جواب با ارجاع به اسناد در نتیجهٔ همین تسک می‌آید'.tr);
      final id = res['task_id'] as String?;
      if (id != null) Navigator.push(context, MaterialPageRoute(builder: (_) => TaskPage(taskId: id)));
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
  }

  @override
  Widget build(BuildContext context) {
    final sources = ((r?['sources'] ?? []) as List).cast<Map<String, dynamic>>();
    return Scaffold(
      appBar: AppBar(title: Text(widget.p == null ? 'بپرس از اسناد'.tr : 'بپرس از {0}'.trArgs([widget.p!.name]))),
      body: ListView(padding: const EdgeInsets.all(12), children: [
        TextField(
          controller: q,
          minLines: 1,
          maxLines: 4,
          textInputAction: TextInputAction.search,
          onSubmitted: (_) => _ask(),
          decoration: InputDecoration(
            hintText: 'مثلاً: سطح مقطع کابل اصلی در آخرین ریویژن چند است؟'.tr,
            border: const OutlineInputBorder(),
            suffixIcon: IconButton(icon: const Icon(Icons.search), onPressed: busy ? null : _ask),
          ),
        ),
        const SizedBox(height: 8),
        Wrap(spacing: 8, children: [
          FilledButton.icon(onPressed: busy ? null : _ask, icon: const Icon(Icons.manage_search), label: Text('جستجو در اسناد و تصمیم‌ها'.tr)),
          if (widget.p != null)
            OutlinedButton.icon(onPressed: _askAi, icon: const Icon(Icons.smart_toy_outlined), label: Text('جواب کامل از هوش مصنوعی'.tr)),
        ]),
        if (busy) const Padding(padding: EdgeInsets.all(16), child: Center(child: CircularProgressIndicator())),
        if (r != null && sources.isEmpty) Padding(padding: EdgeInsets.all(16), child: Text('چیزی در اسناد، تصمیم‌ها و تسک‌ها پیدا نشد.'.tr)),
        for (final h in sources) _hit(context, h),
      ]),
    );
  }

  Widget _hit(BuildContext context, Map<String, dynamic> h) {
    final s = (h['source'] as Map).cast<String, dynamic>();
    final type = h['type'] as String;
    final (icon, title) = switch (type) {
      'document' => (
          Icons.description_outlined,
          [s['doc_code'] ?? s['path'], if (s['revision'] != null) 'Rev ${s['revision']}', 'v${s['version']}'].join(' · ')
        ),
      'memory' => (Icons.psychology_outlined, s['kind'] == 'decision' ? 'تصمیم'.tr : 'حافظه'.tr),
      _ => (Icons.task_alt, 'تسک: {0}'.trArgs([s['title'] ?? ''])),
    };
    return Card(
      child: ListTile(
        leading: Icon(icon),
        title: Text(title, textDirection: type == 'document' ? TextDirection.ltr : null, textAlign: TextAlign.start),
        subtitle: Text((h['passage'] ?? '') as String, maxLines: 8, overflow: TextOverflow.ellipsis),
        onTap: switch (type) {
          'document' => () => showDocumentDetail(context, s['file_id'] as String),
          'task' => () => Navigator.push(context, MaterialPageRoute(builder: (_) => TaskPage(taskId: s['id'] as String))),
          _ => null,
        },
      ),
    );
  }
}

// ======================================================================= forecast / S-curve

class ForecastPage extends StatefulWidget {
  const ForecastPage({super.key, required this.p});
  final Project p;
  @override
  State<ForecastPage> createState() => _ForecastPageState();
}

class _ForecastPageState extends State<ForecastPage> {
  late Future<Map<String, dynamic>> data = context.read<Api>().tool('get_forecast', {'project_id': widget.p.id});

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text('پیشرفت مدارک و پیش‌بینی'.tr)),
      body: FutureBuilder<Map<String, dynamic>>(
        future: data,
        builder: (_, s) {
          if (s.hasError) return EmptyHint('${s.error}', icon: Icons.cloud_off);
          if (!s.hasData) return const Center(child: CircularProgressIndicator());
          final d = s.data!;
          final series = ((d['series'] ?? []) as List).cast<Map<String, dynamic>>();
          final disc = ((d['disciplines'] ?? []) as List).cast<Map<String, dynamic>>();
          final total = _i(d['total']) ?? 0;
          if (total == 0) {
            return EmptyHint('هنوز مدرکی در MDL نیست. برای مدارک تاریخ برنامه‌ای ارسال بدهید تا منحنی S ساخته شود.'.tr, icon: Icons.show_chart);
          }
          String pct(Object? v) => v == null ? '—' : '{0}٪'.trArgs([faDigits(((v as num) * 100).round())]);
          final cs = Theme.of(context).colorScheme;
          return ListView(padding: const EdgeInsets.all(12), children: [
            Wrap(spacing: 8, runSpacing: 8, children: [
              Chip(label: Text('کل مدارک: {0}'.trArgs([faDigits(total)]))),
              Chip(label: Text('ارسال‌شده: {0} ({1})'.trArgs([faDigits(d['issued']), pct(d['progress'])]))),
              Chip(label: Text('طبق برنامه تا امروز: {0} ({1})'.trArgs([faDigits(d['planned_by_now']), pct(d['planned_progress'])]))),
            ]),
            if (series.length > 1)
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(12),
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text('منحنی S (تجمعی، هفتگی)'.tr, style: Theme.of(context).textTheme.titleMedium),
                    const SizedBox(height: 4),
                    Row(children: [
                      _legend(cs.outline, 'برنامه'.tr),
                      const SizedBox(width: 16),
                      _legend(cs.primary, 'واقعی'.tr),
                    ]),
                    const SizedBox(height: 8),
                    Directionality(
                      textDirection: TextDirection.ltr,
                      child: SizedBox(
                        height: 220,
                        child: CustomPaint(
                          size: Size.infinite,
                          painter: _SCurve(series, total, cs.outline, cs.primary, Theme.of(context).textTheme.bodySmall!),
                        ),
                      ),
                    ),
                  ]),
                ),
              ),
            Card(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Padding(padding: const EdgeInsets.all(12), child: Text('به تفکیک دیسیپلین'.tr, style: Theme.of(context).textTheme.titleMedium)),
                for (final x in disc)
                  ListTile(
                    dense: true,
                    leading: Icon(
                      x['stalled'] == true ? Icons.pause_circle_outline : (x['behind'] == true ? Icons.warning_amber : Icons.check_circle_outline),
                      color: x['stalled'] == true || x['behind'] == true ? Colors.orange.shade800 : Colors.green,
                    ),
                    title: Text(('{0} — ' '{1} از {2}').trArgs([(x['discipline'] ?? '') == '' ? 'بدون دیسیپلین'.tr : x['discipline'], faDigits(x['issued']), faDigits(x['total'])])),
                    subtitle: Text([
                      'مانده: {0}'.trArgs([faDigits(x['remaining'])]),
                      if ((_i(x['late']) ?? 0) > 0) 'عقب از برنامه: {0}'.trArgs([faDigits(x['late'])]),
                      'سرعت: {0} مدرک در هفته'.trArgs([faDigits(x['rate_per_week'])]),
                      if (x['forecast_finish'] != null) 'پیش‌بینی پایان: {0}'.trArgs([jDate(DateTime.parse(x['forecast_finish']).millisecondsSinceEpoch)]),
                      if (x['last_planned'] != null) 'پایان برنامه: {0}'.trArgs([jDate(DateTime.parse(x['last_planned']).millisecondsSinceEpoch)]),
                      if (x['stalled'] == true) 'در ۸ هفتهٔ اخیر ارسالی نبوده'.tr,
                    ].join(' · ')),
                  ),
              ]),
            ),
          ]);
        },
      ),
    );
  }

  Widget _legend(Color c, String t) => Row(children: [Container(width: 14, height: 3, color: c), const SizedBox(width: 6), Text(t)]);
}

class _SCurve extends CustomPainter {
  _SCurve(this.series, this.total, this.planColor, this.actualColor, this.label);
  final List<Map<String, dynamic>> series;
  final int total;
  final Color planColor, actualColor;
  final TextStyle label;

  @override
  void paint(Canvas canvas, Size size) {
    const left = 34.0, bottom = 20.0;
    final w = size.width - left - 4, h = size.height - bottom - 4;
    final n = series.length;
    final top = max(1, total);
    final grid = Paint()
      ..color = planColor.withValues(alpha: 0.25)
      ..strokeWidth = 1;
    for (var k = 0; k <= 4; k++) {
      final y = 4 + h - h * k / 4;
      canvas.drawLine(Offset(left, y), Offset(left + w, y), grid);
      _text(canvas, '${(top * k / 4).round()}', Offset(0, y - 7));
    }
    Offset pt(int i, num v) => Offset(left + (n == 1 ? 0 : w * i / (n - 1)), 4 + h - h * v / top);
    Path line(String key) {
      final p = Path();
      var started = false;
      for (var i = 0; i < n; i++) {
        final v = series[i][key];
        if (v == null) continue;
        final o = pt(i, v as num);
        started ? p.lineTo(o.dx, o.dy) : p.moveTo(o.dx, o.dy);
        started = true;
      }
      return p;
    }

    canvas.drawPath(
        line('planned'),
        Paint()
          ..color = planColor
          ..style = PaintingStyle.stroke
          ..strokeWidth = 2);
    canvas.drawPath(
        line('actual'),
        Paint()
          ..color = actualColor
          ..style = PaintingStyle.stroke
          ..strokeWidth = 3
          ..strokeCap = StrokeCap.round);
    final step = max(1, (n / 5).ceil());
    for (var i = 0; i < n; i += step) {
      _text(canvas, (series[i]['week'] as String).substring(5), Offset(pt(i, 0).dx - 14, size.height - bottom + 4));
    }
  }

  void _text(Canvas c, String s, Offset o) {
    final tp = TextPainter(text: TextSpan(text: s, style: label), textDirection: TextDirection.ltr)..layout();
    tp.paint(c, o);
  }

  @override
  bool shouldRepaint(covariant _SCurve old) => old.series != series;
}

// ======================================================================= commitments

class CommitmentsPage extends StatefulWidget {
  const CommitmentsPage({super.key, required this.p});
  final Project p;
  @override
  State<CommitmentsPage> createState() => _CommitmentsPageState();
}

class _CommitmentsPageState extends State<CommitmentsPage> {
  String status = 'open';
  Future<Map<String, dynamic>>? data;
  Api get api => context.read<Api>();

  @override
  void initState() {
    super.initState();
    _reload();
  }

  void _reload() => setState(() { data = api.tool('list_commitments', {'project_id': widget.p.id, 'status': status}); });

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text('تعهدات'.tr)),
      body: Column(children: [
        Padding(
          padding: const EdgeInsets.all(8),
          child: SegmentedButton<String>(
            segments: [
              ButtonSegment(value: 'open', label: Text('باز'.tr)),
              ButtonSegment(value: 'done', label: Text('انجام‌شده'.tr)),
              ButtonSegment(value: 'all', label: Text('همه'.tr)),
            ],
            selected: {status},
            onSelectionChanged: (v) {
              status = v.first;
              _reload();
            },
          ),
        ),
        Padding(
          padding: EdgeInsets.symmetric(horizontal: 12),
          child: Text('هوش مصنوعی از هر نامه و صورتجلسهٔ جدید تعهدات («تا فلان تاریخ ارسال می‌کنیم…») را بیرون می‌کشد.'.tr,
              style: TextStyle(fontSize: 12)),
        ),
        Expanded(
          child: FutureBuilder<Map<String, dynamic>>(
            future: data,
            builder: (_, s) {
              if (s.hasError) return EmptyHint('${s.error}', icon: Icons.cloud_off);
              if (!s.hasData) return const Center(child: CircularProgressIndicator());
              final list = ((s.data!['commitments'] ?? []) as List).cast<Map<String, dynamic>>();
              if (list.isEmpty) return EmptyHint('تعهدی ثبت نشده.'.tr, icon: Icons.handshake_outlined);
              return ListView.separated(
                itemCount: list.length,
                separatorBuilder: (_, _) => const Divider(height: 1),
                itemBuilder: (_, i) {
                  final c = list[i];
                  final ours = c['owed_by'] == 'us';
                  return ListTile(
                    leading: Icon(ours ? Icons.outbound_outlined : Icons.call_received,
                        color: c['overdue'] == true ? Colors.red : null),
                    title: Text(c['text'] as String),
                    subtitle: Text([
                      ours ? 'تعهد ما'.tr : 'تعهد {0}'.trArgs([c['party'] ?? 'طرف مقابل'.tr]),
                      if (c['due_at'] != null) 'تا {0}{1}'.trArgs([jDate(_i(c['due_at'])), c['overdue'] == true ? ' (گذشته)'.tr : '']),
                      if (c['doc_code'] != null || c['path'] != null) 'از {0}'.trArgs([c['doc_code'] ?? (c['path'] as String).split('/').last]),
                    ].join(' · ')),
                    onTap: c['file_id'] == null ? null : () => showDocumentDetail(context, c['file_id'] as String),
                    trailing: c['status'] != 'open'
                        ? Text(c['status'] == 'done' ? 'انجام شد'.tr : 'لغو'.tr)
                        : PopupMenuButton<String>(
                            onSelected: (v) async {
                              try {
                                await api.tool('update_commitment', {'commitment_id': c['id'], 'status': v});
                                _reload();
                              } on ApiException catch (e) {
                                if (context.mounted) toast(context, e.message);
                              }
                            },
                            itemBuilder: (_) => [
                              PopupMenuItem(value: 'done', child: Text('انجام شد'.tr)),
                              PopupMenuItem(value: 'cancelled', child: Text('لغو'.tr)),
                            ],
                          ),
                  );
                },
              );
            },
          ),
        ),
      ]),
    );
  }
}

// ======================================================================= transmittals

class TransmittalsPage extends StatefulWidget {
  const TransmittalsPage({super.key, required this.p});
  final Project p;
  @override
  State<TransmittalsPage> createState() => _TransmittalsPageState();
}

class _TransmittalsPageState extends State<TransmittalsPage> {
  late Future<Map<String, dynamic>> data = context.read<Api>().tool('list_transmittals', {'project_id': widget.p.id});

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: Text('ترنسمیتال‌ها'.tr)),
        body: FutureBuilder<Map<String, dynamic>>(
          future: data,
          builder: (_, s) {
            if (s.hasError) return EmptyHint('${s.error}', icon: Icons.cloud_off);
            if (!s.hasData) return const Center(child: CircularProgressIndicator());
            final list = ((s.data!['transmittals'] ?? []) as List).cast<Map<String, dynamic>>();
            if (list.isEmpty) {
              return EmptyHint('هنوز ترنسمیتالی ساخته نشده.\nدر MDL مدارک را انتخاب کنید و «ترنسمیتال» بزنید.'.tr, icon: Icons.send_outlined);
            }
            return ListView(children: [
              for (final t in list)
                ListTile(
                  leading: const Icon(Icons.description_outlined),
                  title: Text('${t['number']} — ${t['purpose_label']}', textDirection: TextDirection.rtl),
                  subtitle: Text([
                    '{0} مدرک'.trArgs([faDigits(t['documents'])]),
                    if (t['to_party'] != null) 'به {0}'.trArgs([t['to_party']]),
                    if (t['subject'] != null) '${t['subject']}',
                    '${t['author']} · ${jDate(_i(t['created_at']), time: true)}',
                  ].join(' · ')),
                  trailing: IconButton(
                      icon: const Icon(Icons.print_outlined), tooltip: 'نسخهٔ چاپی'.tr, onPressed: () => saveTransmittal(context, t['id'] as String, t['number'] as String)),
                ),
            ]);
          },
        ),
      );
}

/// Downloads the printable transmittal (HTML, opens in any browser / prints to PDF).
Future<void> saveTransmittal(BuildContext context, String id, String number) async {
  try {
    final bytes = await context.read<Api>().download('/api/transmittals/$id.html');
    final where = await saveBytes(bytes, '$number.html');
    if (context.mounted && !kIsWeb) toast(context, 'ذخیره شد: {0}'.trArgs([where]));
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
  }
}

/// MDL → selected documents → a transmittal (number, register update, printable sheet).
Future<void> createTransmittal(BuildContext context, Project p, List<Map<String, dynamic>> docs) async {
  final api = context.read<Api>();
  final purposes = {
    'for_review': 'جهت بررسی'.tr,
    'for_approval': 'جهت تأیید'.tr,
    'for_information': 'جهت اطلاع'.tr,
    'for_construction': 'جهت اجرا'.tr,
    'as_built': 'چون‌ساخت'.tr,
  };
  var purpose = 'for_review';
  var setStatus = true;
  var portal = false;
  int? due;
  final to = TextEditingController(text: p.clientName);
  final subject = TextEditingController();
  final note = TextEditingController();
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, set) => AlertDialog(
        title: Text('ترنسمیتال {0} مدرک'.trArgs([faDigits(docs.length)])),
        content: SizedBox(
          width: 480,
          child: SingleChildScrollView(
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              DropdownButtonFormField<String>(
                initialValue: purpose,
                decoration: InputDecoration(labelText: 'هدف ارسال'.tr),
                items: [for (final e in purposes.entries) DropdownMenuItem(value: e.key, child: Text(e.value))],
                onChanged: (v) => set(() => purpose = v ?? purpose),
              ),
              TextField(controller: to, decoration: InputDecoration(labelText: 'گیرنده'.tr)),
              TextField(controller: subject, decoration: InputDecoration(labelText: 'موضوع'.tr)),
              TextField(controller: note, maxLines: 3, minLines: 1, decoration: InputDecoration(labelText: 'توضیح'.tr)),
              ContractDateField(label: 'مهلت پاسخ'.tr, value: due, onChanged: (v) => set(() => due = v)),
              CheckboxListTile(
                contentPadding: EdgeInsets.zero,
                value: setStatus,
                title: Text('وضعیت مدارک در MDL به‌روز شود'.tr),
                onChanged: (v) => set(() => setStatus = v ?? true),
              ),
              CheckboxListTile(
                contentPadding: EdgeInsets.zero,
                value: portal,
                title: Text('انتشار در درگاه کارفرما'.tr),
                subtitle: Text('مدارک برای کارفرما/مشاور قابل مشاهده می‌شود و ایمیل اطلاع‌رسانی می‌رود'.tr),
                onChanged: (v) => set(() => portal = v ?? false),
              ),
              const Divider(),
              for (final d in docs)
                Text('• ${d['doc_code'] ?? ''} Rev ${d['revision'] ?? '—'} — ${d['doc_title'] ?? (d['path'] as String).split('/').last}',
                    style: const TextStyle(fontSize: 12)),
            ]),
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('انصراف'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('ساخت ترنسمیتال'.tr)),
        ],
      ),
    ),
  );
  if (ok != true || !context.mounted) return;
  try {
    final r = await api.tool('create_transmittal', {
      'project_id': p.id,
      'file_ids': [for (final d in docs) d['id']],
      'purpose': purpose,
      if (to.text.trim().isNotEmpty) 'to_party': to.text.trim(),
      if (subject.text.trim().isNotEmpty) 'subject': subject.text.trim(),
      if (note.text.trim().isNotEmpty) 'note': note.text.trim(),
      'set_status': setStatus,
      if (due != null) 'reply_due': contractDayText(due),
      if (portal) 'portal': true,
    });
    if (!context.mounted) return;
    final pr = r['portal'];
    toast(
        context,
        pr is Map && pr['emailed'] != null
            ? 'ترنسمیتال {0} ساخته و در درگاه منتشر شد ({1} ایمیل)'.trArgs([r['number'], faDigits(pr['emailed'])])
            : pr is Map && pr['error'] != null
                ? 'ترنسمیتال {0} ساخته شد؛ درگاه: {1}'.trArgs([r['number'], pr['error']])
                : 'ترنسمیتال {0} ساخته شد'.trArgs([r['number']]));
    await saveTransmittal(context, r['transmittal_id'] as String, r['number'] as String);
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
  }
}
