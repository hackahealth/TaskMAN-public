import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../store.dart';
import 'common.dart';
import '../l10n.dart';

Map<String, String> get jobKinds => {
  'process_all': 'همهٔ کارهای معوق'.tr,
  'triage_inbox': 'دسته‌بندی صندوق ورودی'.tr,
  'extract_subtasks': 'استخراج زیرتسک از یادداشت‌ها'.tr,
  'refresh_briefs': 'به‌روزرسانی خلاصهٔ پروژه‌ها'.tr,
  'custom': 'دستور دلخواه'.tr,
};

/// Scheduled AI jobs: the user decides what runs automatically and how often; the runner on the PC
/// (LM Studio + Windows Task Scheduler) takes due jobs and reports results here.
class JobsCard extends StatefulWidget {
  const JobsCard({super.key});
  @override
  State<JobsCard> createState() => _JobsCardState();
}

class _JobsCardState extends State<JobsCard> {
  List<Map<String, dynamic>>? jobs;
  String? error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final r = await context.read<Api>().tool('list_agent_jobs');
      if (mounted) {
        setState(
          () => jobs = ((r['jobs'] ?? []) as List).cast<Map<String, dynamic>>(),
        );
      }
    } on ApiException catch (e) {
      if (mounted) {
        setState(
          () => error = e.status == 404
              ? 'سرور قدیمی است؛ نسخهٔ جدید سرور را نصب کنید.'.tr
              : e.message,
        );
      }
    } catch (_) {
      if (mounted) setState(() => error = 'عدم اتصال به سرور'.tr);
    }
  }

  Future<void> _call(String tool, Map<String, dynamic> args) async {
    try {
      await context.read<Api>().tool(tool, args);
      await _load();
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
  }

  Future<void> _edit(Map<String, dynamic>? j) async {
    final state = context.read<AppState>();
    final connections = await context.read<Api>().tool('list_connected_models');
    if (!mounted) return;
    final agents = (connections['agents'] ?? []) as List;
    int? connectionId = (j?['connection_id'] as num?)?.toInt();
    final name = TextEditingController(text: j?['name'] as String?);
    final prompt = TextEditingController(text: j?['prompt'] as String?);
    final interval = TextEditingController(
      text: '${j?['interval_minutes'] ?? 60}',
    );
    var kind = (j?['kind'] ?? 'process_all') as String;
    var projectId = j?['project_id'] as String?;
    var enabled = (j?['enabled'] ?? 1) == 1;
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text(j == null ? 'کار خودکار جدید'.tr : 'ویرایش کار خودکار'.tr),
          content: SizedBox(
            width: 480,
            child: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  DropdownButtonFormField<int>(
                    initialValue: connectionId,
                    decoration: InputDecoration(
                      labelText: 'اتصال مدل اجراکننده'.tr,
                    ),
                    items: [
                      DropdownMenuItem<int>(
                        value: null,
                        child: Text('هر اتصال مجاز'.tr),
                      ),
                      for (final agent in agents)
                        DropdownMenuItem<int>(
                          value: (agent['id'] as num).toInt(),
                          child: Text(agent['name']),
                        ),
                    ],
                    onChanged: (v) => set(() => connectionId = v),
                  ),
                  TextField(
                    controller: name,
                    decoration: InputDecoration(labelText: 'نام'.tr),
                  ),
                  DropdownButtonFormField<String>(
                    initialValue: kind,
                    decoration: InputDecoration(labelText: 'چه کاری'.tr),
                    items: [
                      for (final e in jobKinds.entries)
                        DropdownMenuItem(value: e.key, child: Text(e.value)),
                    ],
                    onChanged: (v) => set(() => kind = v ?? kind),
                  ),
                  DropdownButtonFormField<String?>(
                    initialValue: projectId,
                    decoration: InputDecoration(labelText: 'پروژه'.tr),
                    items: [
                      DropdownMenuItem(
                        value: null,
                        child: Text('همهٔ پروژه‌ها'.tr),
                      ),
                      for (final p in state.projects)
                        DropdownMenuItem(value: p.id, child: Text(p.name)),
                    ],
                    onChanged: (v) => set(() => projectId = v),
                  ),
                  TextField(
                    controller: prompt,
                    maxLines: 5,
                    minLines: 1,
                    decoration: InputDecoration(
                      labelText: kind == 'custom'
                          ? 'دستور (لازم)'.tr
                          : 'توضیح اضافه (اختیاری)'.tr,
                    ),
                  ),
                  TextField(
                    controller: interval,
                    keyboardType: TextInputType.number,
                    decoration: InputDecoration(
                      labelText: 'هر چند دقیقه یک‌بار (۵ تا ۱۰۰۸۰)'.tr,
                    ),
                  ),
                  SwitchListTile(
                    value: enabled,
                    title: Text('فعال'.tr),
                    onChanged: (v) => set(() => enabled = v),
                  ),
                ],
              ),
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(ctx, false),
              child: Text('انصراف'.tr),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(ctx, true),
              child: Text('ذخیره'.tr),
            ),
          ],
        ),
      ),
    );
    if (ok != true) return;
    await _call('save_agent_job', {
      'job_id': ?j?['id'],
      'name': name.text.trim().isEmpty ? jobKinds[kind] : name.text.trim(),
      'agent_id': connectionId,
      'kind': kind,
      'project_id': projectId,
      'prompt': prompt.text.trim(),
      'interval_minutes': int.tryParse(interval.text.trim()) ?? 60,
      'enabled': enabled,
    });
  }

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    'کارهای خودکار (زمان‌بندی‌شده)'.tr,
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                ),
                IconButton(
                  tooltip: 'به‌روز کردن'.tr,
                  icon: const Icon(Icons.refresh),
                  onPressed: _load,
                ),
                FilledButton.tonalIcon(
                  icon: const Icon(Icons.add),
                  label: Text('کار جدید'.tr),
                  onPressed: () => _edit(null),
                ),
              ],
            ),
            Text(
              ('این کارها را «اجراکنندهٔ ویندوز» با مدل LM Studio روی کامپیوتر شما در زمان‌های تعیین‌شده انجام می‌دهد ' '(integrations/local-runner). نتیجهٔ هر اجرا اینجا و در هیستوری پروژه ثبت می‌شود.').tr,
            ),
            if (error != null)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Text(error!),
              ),
            if (jobs != null && jobs!.isEmpty)
              Padding(
                padding: EdgeInsets.only(top: 8),
                child: Text('هنوز کاری تعریف نشده.'.tr),
              ),
            for (final j in jobs ?? const <Map<String, dynamic>>[])
              ExpansionTile(
                leading: Icon(
                  j['enabled'] == 1
                      ? (j['last_status'] == 'error'
                            ? Icons.error_outline
                            : Icons.schedule)
                      : Icons.pause_circle_outline,
                ),
                title: Text('${j['name']}'),
                subtitle: Text(
                  ('{0} · ' '{1} · ' 'هر {2} دقیقه' '{3}').trArgs([jobKinds[j['kind']] ?? j['kind'], j['project_id'] == null ? 'همهٔ پروژه‌ها'.tr : (state.project(j['project_id'] as String)?.name ?? ''), faDigits(j['interval_minutes']), j['last_run_at'] == null ? '' : ' · آخرین اجرا {0}'.trArgs([relTime(j['last_run_at'] as int)])]),
                ),
                children: [
                  if (j['last_result'] != null)
                    Padding(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 16,
                        vertical: 4,
                      ),
                      child: SelectableText(
                        'نتیجهٔ آخرین اجرا ({0}):\n{1}'.trArgs([j['last_status'], j['last_result']]),
                      ),
                    ),
                  OverflowBar(
                    alignment: MainAxisAlignment.end,
                    children: [
                      TextButton(
                        onPressed: () =>
                            _call('run_agent_job_now', {'job_id': j['id']}),
                        child: Text('اجرا در اولین فرصت'.tr),
                      ),
                      TextButton(
                        onPressed: () => _edit(j),
                        child: Text('ویرایش'.tr),
                      ),
                      TextButton(
                        onPressed: () async {
                          if (await confirm(
                            context,
                            'کار «{0}» حذف شود؟'.trArgs([j['name']]),
                          )) {
                            await _call('delete_agent_job', {
                              'job_id': j['id'],
                            });
                          }
                        },
                        child: Text('حذف'.tr),
                      ),
                    ],
                  ),
                ],
              ),
          ],
        ),
      ),
    );
  }
}
