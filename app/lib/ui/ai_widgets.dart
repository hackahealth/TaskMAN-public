import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../models.dart';
import '../store.dart';
import 'common.dart';
import 'insights.dart';
import 'portal_page.dart';
import 'signers_page.dart';
import 'task_page.dart';
import '../l10n.dart';

int? _i(Object? v) => v is num ? v.toInt() : int.tryParse('${v ?? ''}');

Map<String, String> get _kindLabels => {'claude': 'Claude', 'gpt': 'ChatGPT', 'gemini': 'Gemini', 'local': 'مدل محلی'.tr, 'other': 'سایر'.tr};

/// Chips of connected models: name, kind, reported model/version, online state.
class ConnectedModels extends StatelessWidget {
  const ConnectedModels(this.agents, {super.key, this.dense = false});
  final List<Map<String, dynamic>> agents;
  final bool dense;

  @override
  Widget build(BuildContext context) {
    final list = agents.where((a) => a['connected'] == true).toList();
    if (list.isEmpty) {
      return Text('هیچ مدلی وصل نیست. از صفحهٔ «هوش مصنوعی» یک مدل را وصل کنید.'.tr);
    }
    return Wrap(spacing: 6, runSpacing: 4, children: [
      for (final a in list)
        Tooltip(
          message: [
            'نوع: {0}'.trArgs([_kindLabels[a['kind']] ?? a['kind']]),
            if (a['model'] != null) 'مدل: {0}'.trArgs([a['model']]),
            if (a['client'] != null) 'کلاینت: {0}'.trArgs([a['client']]),
            'آخرین فعالیت: {0}'.trArgs([a['last_seen_at'] == null ? 'هرگز'.tr : relTime(_i(a['last_seen_at']))]),
          ].join('\n'),
          child: Chip(
            visualDensity: dense ? VisualDensity.compact : null,
            avatar: Icon(Icons.circle,
                size: 10, color: a['online'] == true ? Colors.green : (a['active'] == true ? Colors.amber : Colors.grey)),
            label: Text('${a['name']}${a['model'] != null ? ' · ${a['model']}' : ''}'),
          ),
        ),
    ]);
  }
}

/// Project home: what the AIs are doing now (tasks with model and test/run, running jobs), what is scheduled,
/// recent AI actions, connected models and the file/letter counts. Refreshes every 30 s.
class ProjectOverviewTab extends StatefulWidget {
  const ProjectOverviewTab(this.p, {super.key, this.onOpenTab});
  final Project p;
  final void Function(int tab)? onOpenTab;
  @override
  State<ProjectOverviewTab> createState() => _ProjectOverviewTabState();
}

class _ProjectOverviewTabState extends State<ProjectOverviewTab> {
  Map<String, dynamic>? act;
  Map<String, dynamic>? files;
  String? error;
  Timer? timer;

  @override
  void initState() {
    super.initState();
    _load();
    timer = Timer.periodic(const Duration(seconds: 30), (_) => _load());
  }

  @override
  void dispose() {
    timer?.cancel();
    super.dispose();
  }

  Future<void> _load() async {
    final api = context.read<Api>();
    try {
      final r = await Future.wait([
        api.tool('get_ai_activity', {'project_id': widget.p.id, 'limit': 15}),
        api.tool('files_overview', {'project_id': widget.p.id}),
      ]);
      if (mounted) {
        setState(() {
          act = r[0];
          files = r[1];
          error = null;
        });
      }
    } on ApiException catch (e) {
      if (mounted) setState(() => error = e.message);
    } catch (e) {
      if (mounted) setState(() => error = '$e');
    }
  }

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final tt = Theme.of(context).textTheme;
    if (act == null) {
      return error == null
          ? const Center(child: CircularProgressIndicator())
          : EmptyHint('دریافت وضعیت از سرور ممکن نشد: {0}'.trArgs([error]), icon: Icons.cloud_off);
    }
    final working = (act!['working'] as List).cast<Map<String, dynamic>>();
    final running = (act!['jobs_running'] as List).cast<Map<String, dynamic>>();
    final scheduled = (act!['jobs_scheduled'] as List).cast<Map<String, dynamic>>();
    final recent = (act!['recent'] as List).cast<Map<String, dynamic>>();
    final agents = (act!['connected'] as List).cast<Map<String, dynamic>>();
    final queued = ((act!['queued'] ?? []) as List).cast<Map<String, dynamic>>();
    final openTasks = _countOpen(state);
    final f = files ?? {};
    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(padding: const EdgeInsets.all(12), children: [
        Wrap(spacing: 8, runSpacing: 8, children: [
          _stat(Icons.task_alt, 'تسک باز'.tr, openTasks, () => widget.onOpenTab?.call(1)),
          _stat(Icons.mark_email_unread_outlined, 'نامهٔ باز'.tr, _i(f['open_letters']) ?? 0, () => widget.onOpenTab?.call(2),
              alert: (_i(f['overdue_letters']) ?? 0) > 0),
          _stat(Icons.rate_review_outlined, 'کامنت باز'.tr, _i(f['open_comments']) ?? 0, () => widget.onOpenTab?.call(2)),
          _stat(Icons.table_rows_outlined, 'مدرک در MDL'.tr, _i(f['documents']) ?? 0, () => widget.onOpenTab?.call(3)),
        ]),
        const SizedBox(height: 8),
        TokenUsageCard(widget.p),
        SignersMissingBanner(widget.p),
        PortalBanner(widget.p),
        const SizedBox(height: 8),
        ProjectInsightButtons(widget.p),
        const SizedBox(height: 12),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Row(children: [
                const Icon(Icons.smart_toy_outlined),
                const SizedBox(width: 8),
                Expanded(child: Text('الان هوش مصنوعی چه می‌کند؟'.tr, style: tt.titleMedium)),
                Text('به‌روزرسانی هر ۳۰ ثانیه'.tr, style: tt.bodySmall),
                IconButton(icon: const Icon(Icons.refresh), onPressed: _load),
              ]),
              if (working.isEmpty && running.isEmpty)
                Padding(padding: EdgeInsets.symmetric(vertical: 8), child: Text('در این لحظه هیچ مدلی روی این پروژه کار نمی‌کند.'.tr)),
              for (final w in working)
                ListTile(
                  contentPadding: EdgeInsets.zero,
                  leading: const _Pulse(),
                  title: Text('${w['who']}${w['model'] != null ? ' (${w['model']})' : ''}'),
                  subtitle: Text([
                    if ((w['doing'] ?? '') != '') '${w['doing']}',
                    'تسک: {0}'.trArgs([w['title']]),
                    [
                      if (w['since_at'] != null) 'از {0}'.trArgs([relTime(_i(w['since_at']))]),
                      'مهلت تا {0}'.trArgs([jDate(_i(w['until_at']), time: true)]),
                    ].join(' · '),
                  ].join('\n')),
                  isThreeLine: true,
                  onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => TaskPage(taskId: w['task_id'] as String))),
                ),
              for (final j in running)
                ListTile(
                  contentPadding: EdgeInsets.zero,
                  leading: const _Pulse(),
                  title: Text('${j['claimed_by'] ?? j['runner']}${j['model'] != null ? ' (${j['model']})' : ''}'),
                  subtitle: Text('کار زمان‌بندی‌شده: {0}{1} · شروع {2}'.trArgs([j['name'], j['scope'] == 'all' ? ' (همهٔ پروژه‌ها)'.tr : '', relTime(_i(j['since_at']))])),
                ),
            ]),
          ),
        ),
        if (queued.isNotEmpty)
          Card(
            child: Padding(
              padding: const EdgeInsets.all(12),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text('تسک‌های مجاز برای هوش مصنوعی (در صف)'.tr, style: tt.titleMedium),
                for (final q in queued)
                  ListTile(
                    dense: true,
                    contentPadding: EdgeInsets.zero,
                    leading: const Icon(Icons.hourglass_top),
                    title: Text(q['title'] as String),
                    subtitle: Text([
                      q['for'] == null ? 'هر مدلی که اول بردارد'.tr : 'فقط {0}'.trArgs([q['for']]),
                      if (q['model'] != null) 'مدل پیشنهادی: {0}'.trArgs([q['model']]),
                      if (q['effort'] != null) 'effort: ${q['effort']}',
                    ].join(' · ')),
                    onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => TaskPage(taskId: q['task_id'] as String))),
                  ),
              ]),
            ),
          ),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('مدل‌های متصل'.tr, style: tt.titleMedium),
              const SizedBox(height: 6),
              ConnectedModels(agents),
            ]),
          ),
        ),
        if (scheduled.isNotEmpty)
          Card(
            child: Padding(
              padding: const EdgeInsets.all(12),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text('کارها و تست‌های زمان‌بندی‌شده'.tr, style: tt.titleMedium),
                for (final j in scheduled)
                  ListTile(
                    dense: true,
                    contentPadding: EdgeInsets.zero,
                    leading: Icon(j['enabled'] == true ? Icons.schedule : Icons.pause_circle_outline,
                        color: j['last_status'] == 'error' ? Colors.red : null),
                    title: Text('${j['name']}${j['scope'] == 'all' ? ' (همهٔ پروژه‌ها)'.tr : ''}'),
                    subtitle: Text([
                      j['enabled'] == true ? 'اجرای بعدی: {0}'.trArgs([jDate(_i(j['next_run_at']), time: true)]) : 'متوقف'.tr,
                      'هر {0} دقیقه · اجراکننده: {1}'.trArgs([faDigits(j['interval_minutes']), j['runner']]),
                      if (j['last_run_at'] != null)
                        ('آخرین اجرا {0}: {1}' '{2}').trArgs([relTime(_i(j['last_run_at'])), j['last_status'] == 'ok' ? 'موفق'.tr : 'خطا'.tr, (j['last_result'] ?? '') != '' ? ' — ${j['last_result']}' : '']),
                    ].join('\n')),
                  ),
              ]),
            ),
          ),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('آخرین کارهای هوش مصنوعی در این پروژه'.tr, style: tt.titleMedium),
              if (recent.isEmpty) Padding(padding: EdgeInsets.all(8), child: Text('هنوز کاری ثبت نشده.'.tr)),
              for (final h in recent)
                ListTile(
                  dense: true,
                  contentPadding: EdgeInsets.zero,
                  leading: const Icon(Icons.bolt_outlined),
                  title: Text('${historyActions[h['action']] ?? h['action']}${(h['details'] ?? '') != '' ? ': ${h['details']}' : ''}',
                      maxLines: 3, overflow: TextOverflow.ellipsis),
                  subtitle: Text('${h['actor_name']}${h['model'] != null ? ' (${h['model']})' : ''} · ${relTime(_i(h['created_at']))}'),
                  onTap: h['task_id'] == null
                      ? null
                      : () => Navigator.push(context, MaterialPageRoute(builder: (_) => TaskPage(taskId: h['task_id'] as String))),
                ),
            ]),
          ),
        ),
      ]),
    );
  }

  int _countOpen(AppState state) {
    var n = 0;
    void walk(List<Task> l) {
      for (final t in l) {
        if (!t.isDone) n++;
        walk(state.children(t.id));
      }
    }

    walk(state.rootTasks(widget.p.id));
    return n;
  }

  Widget _stat(IconData icon, String label, int n, VoidCallback onTap, {bool alert = false}) => SizedBox(
        width: 160,
        child: Card(
          child: InkWell(
            onTap: onTap,
            child: Padding(
              padding: const EdgeInsets.all(12),
              child: Row(children: [
                Icon(icon, color: alert ? Colors.red : null),
                const SizedBox(width: 8),
                Expanded(child: Text(label)),
                Text(faDigits(n), style: Theme.of(context).textTheme.titleLarge),
              ]),
            ),
          ),
        ),
      );
}

class _Pulse extends StatefulWidget {
  const _Pulse();
  @override
  State<_Pulse> createState() => _PulseState();
}

class _PulseState extends State<_Pulse> with SingleTickerProviderStateMixin {
  late final AnimationController c = AnimationController(vsync: this, duration: const Duration(milliseconds: 900))..repeat(reverse: true);
  @override
  void dispose() {
    c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) =>
      FadeTransition(opacity: Tween(begin: 0.3, end: 1.0).animate(c), child: const Icon(Icons.memory, color: Colors.green));
}

/// Task page: which model, version and effort is suggested for this task, why, and the connected models.
class AiSuggestionCard extends StatefulWidget {
  const AiSuggestionCard({super.key, required this.taskId});
  final String taskId;
  @override
  State<AiSuggestionCard> createState() => _AiSuggestionCardState();
}

class _AiSuggestionCardState extends State<AiSuggestionCard> {
  Map<String, dynamic>? r;
  String? error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final x = await context.read<Api>().tool('get_ai_suggestion', {'task_id': widget.taskId});
      if (mounted) setState(() => r = x);
    } on ApiException catch (e) {
      // A task created offline is not on the server yet.
      if (mounted) setState(() => error = e.status == 404 ? 'بعد از همگام‌سازی نمایش داده می‌شود.'.tr : e.message);
    } catch (e) {
      if (mounted) setState(() => error = '$e');
    }
  }

  @override
  Widget build(BuildContext context) {
    final tt = Theme.of(context).textTheme;
    if (r == null) {
      return Card(
        child: ListTile(
          leading: const Icon(Icons.auto_awesome_outlined),
          title: Text('مدل پیشنهادی'.tr),
          subtitle: Text(error ?? 'در حال محاسبه…'.tr),
          trailing: error == null ? null : IconButton(icon: const Icon(Icons.refresh), onPressed: _load),
        ),
      );
    }
    final s = (r!['suggestion'] as Map).cast<String, dynamic>();
    final auto = (r!['auto'] as Map).cast<String, dynamic>();
    final agents = (r!['connected'] as List).cast<Map<String, dynamic>>();
    final alts = ((auto['alternatives'] ?? []) as List).cast<Map<String, dynamic>>();
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            const Icon(Icons.auto_awesome_outlined),
            const SizedBox(width: 8),
            Expanded(child: Text('پیشنهاد اجرا با هوش مصنوعی'.tr, style: tt.titleMedium)),
            TextButton.icon(icon: const Icon(Icons.edit, size: 18), label: Text('تغییر'.tr), onPressed: _edit),
          ]),
          const SizedBox(height: 6),
          Wrap(spacing: 8, runSpacing: 6, children: [
            Chip(avatar: const Icon(Icons.memory, size: 18), label: Text('مدل: {0}'.trArgs([s['model']]))),
            Chip(avatar: const Icon(Icons.speed, size: 18), label: Text('effort: ${s['effort']} (${aiEfforts[s['effort']] ?? ''})')),
            if (s['agent'] != null) Chip(avatar: const Icon(Icons.link, size: 18), label: Text('از طریق: {0}'.trArgs([s['agent']]))),
            if (s['source'] == 'set')
              Chip(label: Text('تعیین‌شده توسط {0}'.trArgs([s['set_by'] ?? ''])))
            else
              Chip(label: Text('محاسبهٔ خودکار'.tr)),
          ]),
          if ((s['reason'] ?? '') != '') Padding(padding: const EdgeInsets.only(top: 4), child: Text('دلیل: {0}'.trArgs([s['reason']]))),
          if (s['source'] == 'set')
            Text('پیشنهاد خودکار: {0} · effort {1} — {2}'.trArgs([auto['model'], auto['effort'], auto['reason']]), style: tt.bodySmall),
          if (auto['agent_model'] != null && s['source'] != 'set')
            Text('{0} آخرین بار گزارش داده روی {1} کار می‌کند.'.trArgs([auto['agent'], auto['agent_model']]), style: tt.bodySmall),
          if (alts.isNotEmpty)
            Text('جایگزین‌ها: {0}'.trArgs([alts.map((a) => a['model']).join('، '.tr)]), style: tt.bodySmall),
          const Divider(),
          _permitRow(agents),
          const SizedBox(height: 6),
          Text('مدل‌های متصل'.tr, style: tt.labelLarge),
          const SizedBox(height: 4),
          ConnectedModels(agents, dense: true),
        ]),
      ),
    );
  }

  Widget _permitRow(List<Map<String, dynamic>> agents) {
    final p = ((r!['permit'] ?? {}) as Map).cast<String, dynamic>();
    final cur = p['mode'] == 'agent' ? 'agent:${p['agent']}' : (p['mode'] as String? ?? 'none');
    final names = agents.where((a) => a['connected'] == true).map((a) => a['name'] as String).toList();
    if (p['mode'] == 'agent' && !names.contains(p['agent'])) names.add(p['agent'] as String);
    return Row(children: [
      Icon(cur == 'none' ? Icons.block : Icons.verified_user_outlined, color: cur == 'none' ? null : Colors.green),
      const SizedBox(width: 8),
      Text('مجوز اجرا توسط هوش مصنوعی:'.tr),
      const SizedBox(width: 8),
      Expanded(
        child: DropdownButton<String>(
          isExpanded: true,
          value: cur,
          items: [
            DropdownMenuItem(value: 'none', child: Text('ندارد (فقط وقتی خودم بخواهم)'.tr)),
            DropdownMenuItem(value: 'any', child: Text('هر مدلی که اول بردارد'.tr)),
            for (final n in names) DropdownMenuItem(value: 'agent:$n', child: Text('فقط {0}'.trArgs([n]))),
          ],
          onChanged: (v) async {
            if (v == null || v == cur) return;
            try {
              await context.read<Api>().tool('set_ai_permission', {
                'task_id': widget.taskId,
                'mode': v.startsWith('agent:') ? 'agent' : v,
                if (v.startsWith('agent:')) 'agent': v.substring(6),
              });
              await _load();
            } on ApiException catch (e) {
              if (mounted) toast(context, e.message);
            }
          },
        ),
      ),
    ]);
  }

  Future<void> _edit() async {
    final s = (r!['suggestion'] as Map).cast<String, dynamic>();
    final model = TextEditingController(text: s['source'] == 'set' ? s['model'] as String? : '');
    final reason = TextEditingController(text: s['source'] == 'set' ? s['reason'] as String? : '');
    String? effort = s['source'] == 'set' ? s['effort'] as String? : null;
    final agents = (r!['connected'] as List).cast<Map<String, dynamic>>().where((a) => a['model'] != null).toList();
    final ok = await showDialog<String>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text('مدل و effort این تسک'.tr),
          content: SizedBox(
            width: 420,
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              TextField(
                controller: model,
                textDirection: TextDirection.ltr,
                decoration: InputDecoration(labelText: 'مدل و نسخه'.tr, hintText: 'claude-opus-5-5'),
              ),
              if (agents.isNotEmpty)
                Wrap(spacing: 4, children: [
                  for (final a in agents)
                    ActionChip(label: Text(a['model'] as String), onPressed: () => set(() => model.text = a['model'] as String)),
                ]),
              DropdownButtonFormField<String?>(
                initialValue: effort,
                decoration: const InputDecoration(labelText: 'effort'),
                items: [
                  const DropdownMenuItem(value: null, child: Text('—')),
                  for (final e in aiEfforts.entries) DropdownMenuItem(value: e.key, child: Text('${e.key} (${e.value})')),
                ],
                onChanged: (v) => set(() => effort = v),
              ),
              TextField(controller: reason, decoration: InputDecoration(labelText: 'دلیل (اختیاری)'.tr)),
            ]),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, 'auto'), child: Text('برگشت به خودکار'.tr)),
            TextButton(onPressed: () => Navigator.pop(ctx), child: Text('انصراف'.tr)),
            FilledButton(onPressed: () => Navigator.pop(ctx, 'save'), child: Text('ذخیره'.tr)),
          ],
        ),
      ),
    );
    if (ok == null || !mounted) return;
    try {
      await context.read<Api>().tool('set_ai_suggestion', {
        'task_id': widget.taskId,
        if (ok == 'save' && model.text.trim().isNotEmpty) 'model': model.text.trim(),
        if (ok == 'save' && effort != null) 'effort': effort,
        if (ok == 'save' && reason.text.trim().isNotEmpty) 'reason': reason.text.trim(),
      });
      await _load();
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
  }
}
