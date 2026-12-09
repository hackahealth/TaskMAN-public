import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import '../store.dart';
import '../models.dart';
import 'common.dart';

List<Map<String, dynamic>> _rows(Object? value) => value is List
    ? value.whereType<Map>().map((r) => Map<String, dynamic>.from(r)).toList()
    : [];

/// Provider credentials stay write-only. A refresh never repopulates a secret.
class AiEnginePage extends StatefulWidget {
  const AiEnginePage({super.key});
  @override
  State<AiEnginePage> createState() => _AiEnginePageState();
}

class _AiEnginePageState extends State<AiEnginePage> {
  Future<List<Map<String, dynamic>>>? data;
  bool busy = false;
  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() {
    final api = context.read<Api>();
    setState(() {
      data = Future.wait([
        api.tool('list_ai_connections'),
        api.tool('list_ai_jobs', {'limit': 50}),
        api.tool('configure_ai_engine'),
      ]);
    });
  }

  Future<void> _run(Future<void> Function() action) async {
    setState(() => busy = true);
    try {
      await action();
      if (mounted) _load();
    } catch (e) {
      if (mounted) toast(context, '$e');
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _test(Map<String, dynamic> row) async {
    final projects = context.read<AppState>().projects;
    final projectId = await showDialog<String>(
      context: context,
      builder: (ctx) => SimpleDialog(
        title: Text('پروژه آزمون اتصال'.tr),
        children: [
          for (final p in projects)
            SimpleDialogOption(
              onPressed: () => Navigator.pop(ctx, p.id),
              child: Text(p.name),
            ),
        ],
      ),
    );
    if (projectId == null || !mounted) return;
    await _run(() async {
      final result = await context.read<Api>().tool('test_ai_connection', {
        'connection_id': row['id'],
        'project_id': projectId,
      });
      if (result['job'] == null ||
          result['error'] != null ||
          !['review', 'applied'].contains(result['status'])) {
        throw ApiException(
          '${result['error'] ?? result['reason'] ?? result['status']}',
        );
      }
      if (mounted) toast(context, 'اتصال برقرار است'.tr);
    });
  }

  Future<void> _enqueue() async {
    final api = context.read<Api>();
    final saved = await showDialog<bool>(
      context: context,
      builder: (_) =>
          _JobDialog(api: api, projects: context.read<AppState>().projects),
    );
    if (saved == true && mounted) _load();
  }

  Future<void> _showJob(Map<String, dynamic> job) async {
    await showDialog<void>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('${job['kind']} · ${job['status']}'),
        content: SizedBox(
          width: 700,
          child: SingleChildScrollView(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  'منابع و نتیجه کامل اجرا'.tr,
                  style: Theme.of(ctx).textTheme.titleSmall,
                ),
                SelectableText('${job['input'] ?? ''}'),
                const Divider(),
                SelectableText('${job['last_error'] ?? job['result'] ?? ''}'),
              ],
            ),
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx),
            child: Text('بستن'.tr),
          ),
        ],
      ),
    );
  }

  Future<void> _apply(Map<String, dynamic> job) async {
    if (!await confirm(
      context,
      'نتیجه بررسی‌شده روی داده‌های پروژه اعمال شود؟'.tr,
    )) {
      return;
    }
    if (!mounted) return;
    await _run(() async {
      await context.read<Api>().tool(
        job['kind'] == 'voice' ? 'apply_ai_transcript' : 'apply_ai_job',
        {'job_id': job['id']},
      );
    });
  }

  Future<void> _edit([Map<String, dynamic>? row]) async {
    final api = context.read<Api>();
    final saved = await showDialog<bool>(
      context: context,
      builder: (_) => _ConnectionDialog(api: api, row: row),
    );
    if (saved == true && mounted) _load();
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text('موتور API هوش مصنوعی'.tr),
      actions: [
        IconButton(
          onPressed: busy ? null : _load,
          icon: const Icon(Icons.refresh),
          tooltip: 'تازه‌سازی'.tr,
        ),
      ],
    ),
    floatingActionButton: FloatingActionButton.extended(
      onPressed: busy ? null : () => _edit(),
      icon: const Icon(Icons.add),
      label: Text('افزودن اتصال'.tr),
    ),
    body: FutureBuilder<List<Map<String, dynamic>>>(
      future: data,
      builder: (context, snapshot) {
        if (snapshot.hasError) {
          return Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Text('${snapshot.error}'),
            ),
          );
        }
        if (!snapshot.hasData) {
          return const Center(child: CircularProgressIndicator());
        }
        final connections = _rows(snapshot.data![0]['connections']);
        final jobs = _rows(snapshot.data![1]['jobs']);
        return ListView(
          padding: const EdgeInsets.fromLTRB(16, 16, 16, 96),
          children: [
            Text(
              'اتصال‌ها و بودجه'.tr,
              style: Theme.of(context).textTheme.titleLarge,
            ),
            Text(
              'کلید API فقط هنگام ذخیره ارسال می‌شود؛ برای حفظ کلید قبلی، فیلد را خالی بگذارید.'
                  .tr,
            ),
            if (connections.isEmpty)
              Padding(
                padding: const EdgeInsets.all(16),
                child: Text('اتصالی تعریف نشده است.'.tr),
              ),
            for (final row in connections)
              Card(
                child: ListTile(
                  leading: Icon(
                    row['enabled'] == true
                        ? Icons.cloud_done_outlined
                        : Icons.cloud_off_outlined,
                  ),
                  title: Text('${row['name'] ?? ''}'),
                  subtitle: Text(
                    '${row['model'] ?? ''}\n${row['base_url'] ?? ''}\n${row['capabilities'] ?? []} · ${row['daily_token_limit'] ?? 0} tokens/day',
                  ),
                  isThreeLine: true,
                  onTap: busy ? null : () => _edit(row),
                  trailing: IconButton(
                    icon: const Icon(Icons.network_check),
                    tooltip: 'تست اتصال'.tr,
                    onPressed: busy ? null : () => _test(row),
                  ),
                ),
              ),
            SwitchListTile(
              title: Text('اجرای خودکار صف با API'.tr),
              subtitle: Text(
                'در هر نوبت زمان‌بند سرور حداکثر یک کار اجرا می‌شود.'.tr,
              ),
              value: snapshot.data![2]['enabled'] == true,
              onChanged: busy
                  ? null
                  : (v) => _run(() async {
                      await context.read<Api>().tool('configure_ai_engine', {
                        'enabled': v,
                      });
                    }),
            ),
            const Divider(height: 32),
            Row(
              children: [
                Expanded(
                  child: Text(
                    'صف مشترک کارها'.tr,
                    style: Theme.of(context).textTheme.titleLarge,
                  ),
                ),
                IconButton(
                  onPressed: busy ? null : _enqueue,
                  icon: const Icon(Icons.add_task),
                  tooltip: 'افزودن کار به صف'.tr,
                ),
                TextButton.icon(
                  onPressed: busy
                      ? null
                      : () => _run(() async {
                          final r = await context.read<Api>().tool(
                            'dispatch_ai_job',
                          );
                          if (mounted) {
                            toast(
                              this.context,
                              r['job'] == null
                                  ? 'کاری در صف نیست'.tr
                                  : '${r['status'] ?? ''}',
                            );
                          }
                        }),
                  icon: const Icon(Icons.play_arrow),
                  label: Text('اجرای یک کار'.tr),
                ),
              ],
            ),
            Text('۵۰ اجرای اخیر؛ اجرای API می‌تواند هزینه داشته باشد.'.tr),
            for (final row in jobs)
              Card(
                child: ListTile(
                  title: Text('${row['kind'] ?? ''} · ${row['status'] ?? ''}'),
                  onTap: () => _showJob(row),
                  subtitle: SelectableText(
                    '${row['id']}\n${row['last_error'] ?? row['result'] ?? ''}',
                    maxLines: 5,
                  ),
                  trailing: ['queued', 'retry'].contains(row['status'])
                      ? IconButton(
                          icon: const Icon(Icons.cancel_outlined),
                          tooltip: 'لغو'.tr,
                          onPressed: busy
                              ? null
                              : () => _run(() async {
                                  await context.read<Api>().tool(
                                    'cancel_ai_job',
                                    {'job_id': row['id']},
                                  );
                                }),
                        )
                      : row['status'] == 'review' &&
                            [
                              'brief',
                              'revision_summary',
                              'commitments',
                              'voice',
                            ].contains(row['kind'])
                      ? IconButton(
                          icon: const Icon(Icons.playlist_add_check),
                          tooltip: 'اعمال نتیجه بررسی‌شده'.tr,
                          onPressed: busy ? null : () => _apply(row),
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

class _ConnectionDialog extends StatefulWidget {
  const _ConnectionDialog({required this.api, this.row});
  final Api api;
  final Map<String, dynamic>? row;
  @override
  State<_ConnectionDialog> createState() => _ConnectionDialogState();
}

class _ConnectionDialogState extends State<_ConnectionDialog> {
  final form = GlobalKey<FormState>();
  final fields = <String, TextEditingController>{};
  bool enabled = true,
      local = false,
      private = false,
      embedding = false,
      text = true,
      transcription = false,
      saving = false;
  String? error;
  String adapter = 'openai_compatible';
  @override
  void initState() {
    super.initState();
    final r = widget.row ?? {};
    adapter = r['adapter'] as String? ?? 'openai_compatible';
    for (final k in [
      'name',
      'base_url',
      'model',
      'api_key',
      'priority',
      'daily_token_limit',
      'max_concurrency',
    ]) {
      fields[k] = TextEditingController(
        text:
            '${r[k] ?? switch (k) {
                  'priority' => 10,
                  'daily_token_limit' => 100000,
                  'max_concurrency' => 1,
                  _ => '',
                }}',
      );
    }
    enabled = r['enabled'] != false;
    local = r['local'] == true;
    private = r['allow_private'] == true;
    final capabilities = r['capabilities'] as List? ?? ['text'];
    text = capabilities.contains('text');
    embedding = capabilities.contains('embedding');
    transcription = capabilities.contains('transcription');
  }

  @override
  void dispose() {
    for (final c in fields.values) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _save() async {
    if (!form.currentState!.validate()) return;
    if (!text && !embedding && !transcription) {
      setState(() => error = 'حداقل یک قابلیت انتخاب کنید.'.tr);
      return;
    }
    setState(() {
      saving = true;
      error = null;
    });
    try {
      await widget.api.tool('save_ai_connection', {
        if (widget.row != null) 'connection_id': widget.row!['id'],
        if (widget.row != null) 'base_version': widget.row!['version'],
        'name': fields['name']!.text.trim(),
        'adapter': adapter,
        'base_url': fields['base_url']!.text.trim(),
        'model': fields['model']!.text.trim(),
        if (fields['api_key']!.text.isNotEmpty)
          'api_key': fields['api_key']!.text,
        'capabilities': [
          if (text) 'text',
          if (embedding) 'embedding',
          if (transcription) 'transcription',
        ],
        'enabled': enabled,
        'local': local,
        'allow_private': private,
        for (final k in ['priority', 'daily_token_limit', 'max_concurrency'])
          k: int.parse(fields[k]!.text),
        if (widget.row?['project_ids'] != null)
          'project_ids': widget.row!['project_ids'],
      });
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) setState(() => error = '$e');
    } finally {
      if (mounted) setState(() => saving = false);
    }
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: Text('اتصال API هوش مصنوعی'.tr),
    content: SizedBox(
      width: 560,
      child: Form(
        key: form,
        child: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              if (error != null)
                Text(
                  error!,
                  style: TextStyle(color: Theme.of(context).colorScheme.error),
                ),
              DropdownButtonFormField<String>(
                initialValue: adapter,
                decoration: InputDecoration(labelText: 'نوع API'.tr),
                items: [
                  DropdownMenuItem(
                    value: 'openai_compatible',
                    child: Text('سازگار با OpenAI'.tr),
                  ),
                  DropdownMenuItem(
                    value: 'anthropic_messages',
                    child: Text('بومی Claude'.tr),
                  ),
                  DropdownMenuItem(
                    value: 'gemini_generate_content',
                    child: Text('بومی Gemini'.tr),
                  ),
                ],
                onChanged: saving
                    ? null
                    : (v) => setState(() {
                        if (v == null) return;
                        adapter = v;
                        if (v != 'openai_compatible') {
                          text = true;
                          embedding = false;
                          transcription = false;
                        }
                        if (fields['base_url']!.text.isEmpty ||
                            fields['base_url']!.text ==
                                'https://api.anthropic.com/v1' ||
                            fields['base_url']!.text ==
                                'https://generativelanguage.googleapis.com/v1beta') {
                          fields['base_url']!.text = switch (v) {
                            'anthropic_messages' =>
                              'https://api.anthropic.com/v1',
                            'gemini_generate_content' => 'https://generativelanguage.googleapis.com/v1beta',
                            _ => '',
                          };
                        }
                      }),
              ),
              if (adapter != 'openai_compatible')
                Text('اتصال بومی فقط پردازش متن دارد.'.tr),
              for (final e in {
                'name': 'نام اتصال'.tr,
                'base_url': 'آدرس پایه API'.tr,
                'model': 'شناسه مدل'.tr,
                'api_key': 'کلید API'.tr,
                'priority': 'ترتیب انتخاب'.tr,
                'daily_token_limit': 'سقف توکن روزانه'.tr,
                'max_concurrency': 'حداکثر اجرای هم‌زمان'.tr,
              }.entries)
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 6),
                  child: TextFormField(
                    controller: fields[e.key],
                    obscureText: e.key == 'api_key',
                    enableSuggestions: e.key != 'api_key',
                    autocorrect: false,
                    textDirection: e.key == 'name' ? null : TextDirection.ltr,
                    decoration: InputDecoration(
                      labelText: e.value,
                      border: const OutlineInputBorder(),
                    ),
                    validator: (v) {
                      if (e.key == 'api_key') return null;
                      if (v == null || v.trim().isEmpty) {
                        return 'این فیلد الزامی است.'.tr;
                      }
                      if ([
                        'priority',
                        'daily_token_limit',
                        'max_concurrency',
                      ].contains(e.key)) {
                        final n = int.tryParse(v);
                        if (n == null ||
                            n < (e.key == 'max_concurrency' ? 1 : 0)) {
                          return 'عدد معتبر وارد کنید.'.tr;
                        }
                      }
                      return null;
                    },
                  ),
                ),
              CheckboxListTile(
                value: text,
                title: Text('پردازش متن'.tr),
                onChanged: saving || adapter != 'openai_compatible'
                    ? null
                    : (v) => setState(() => text = v!),
              ),
              CheckboxListTile(
                value: embedding,
                title: Text('نمایه معنایی'.tr),
                onChanged: saving || adapter != 'openai_compatible'
                    ? null
                    : (v) => setState(() => embedding = v!),
              ),
              CheckboxListTile(
                value: transcription,
                title: Text('تبدیل گفتار به متن'.tr),
                onChanged: saving || adapter != 'openai_compatible'
                    ? null
                    : (v) => setState(() => transcription = v!),
              ),
              SwitchListTile(
                value: enabled,
                title: Text('فعال'.tr),
                onChanged: saving ? null : (v) => setState(() => enabled = v),
              ),
              SwitchListTile(
                value: local,
                title: Text('پردازش محلی'.tr),
                onChanged: saving ? null : (v) => setState(() => local = v),
              ),
              SwitchListTile(
                value: private,
                title: Text('اجازه اتصال به شبکه خصوصی'.tr),
                onChanged: saving ? null : (v) => setState(() => private = v),
              ),
            ],
          ),
        ),
      ),
    ),
    actions: [
      TextButton(
        onPressed: saving ? null : () => Navigator.pop(context),
        child: Text('لغو'.tr),
      ),
      FilledButton(onPressed: saving ? null : _save, child: Text('ذخیره'.tr)),
    ],
  );
}

class _JobDialog extends StatefulWidget {
  const _JobDialog({required this.api, required this.projects});
  final Api api;
  final List<Project> projects;
  @override
  State<_JobDialog> createState() => _JobDialogState();
}

class _JobDialogState extends State<_JobDialog> {
  final prompt = TextEditingController();
  final requestKey = 'app:${DateTime.now().microsecondsSinceEpoch}';
  String? projectId, fileId;
  int? fileVersion;
  String kind = 'brief';
  bool localOnly = false, saving = false;
  String? error;
  Future<Map<String, dynamic>>? files;
  @override
  void dispose() {
    prompt.dispose();
    super.dispose();
  }

  void _project(String? id) {
    setState(() {
      projectId = id;
      fileId = null;
      fileVersion = null;
      files = id == null
          ? null
          : widget.api.tool('list_files', {'project_id': id, 'limit': 200});
    });
  }

  Future<void> _save() async {
    if (projectId == null ||
        (['revision_summary', 'commitments'].contains(kind) &&
            fileId == null) ||
        (['custom', 'embedding'].contains(kind) &&
            prompt.text.trim().isEmpty)) {
      setState(() => error = 'پروژه و ورودی‌های لازم را انتخاب کنید.'.tr);
      return;
    }
    setState(() {
      saving = true;
      error = null;
    });
    try {
      await widget.api.tool(
        kind == 'brief' ? 'queue_ai_project_brief' : 'enqueue_ai_job',
        {
          'project_id': projectId,
          'local_only': localOnly,
          if (kind != 'brief') ...{
            'kind': kind,
            'idempotency_key': requestKey,
            if (prompt.text.trim().isNotEmpty) 'prompt': prompt.text.trim(),
            if (['revision_summary', 'commitments'].contains(kind)) ...{
              'source_file_id': fileId,
              'source_version': fileVersion,
            },
          },
        },
      );
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) setState(() => error = '$e');
    } finally {
      if (mounted) setState(() => saving = false);
    }
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: Text('افزودن کار به صف'.tr),
    content: SizedBox(
      width: 580,
      child: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            if (error != null)
              Text(
                error!,
                style: TextStyle(color: Theme.of(context).colorScheme.error),
              ),
            DropdownButtonFormField<String>(
              initialValue: projectId,
              isExpanded: true,
              decoration: InputDecoration(labelText: 'پروژه'.tr),
              items: [
                for (final p in widget.projects)
                  DropdownMenuItem(
                    value: p.id,
                    child: Text(p.name, overflow: TextOverflow.ellipsis),
                  ),
              ],
              onChanged: saving ? null : _project,
            ),
            DropdownButtonFormField<String>(
              initialValue: kind,
              decoration: InputDecoration(labelText: 'نوع کار'.tr),
              items: [
                for (final e in {
                  'brief': 'خلاصه پروژه'.tr,
                  'revision_summary': 'خلاصه ریویژن'.tr,
                  'commitments': 'استخراج تعهدات'.tr,
                  'memory_audit': 'ممیزی حافظه'.tr,
                  'custom': 'دستور سفارشی'.tr,
                  'embedding': 'نمایه معنایی'.tr,
                }.entries)
                  DropdownMenuItem(value: e.key, child: Text(e.value)),
              ],
              onChanged: saving ? null : (v) => setState(() => kind = v!),
            ),
            if (['revision_summary', 'commitments'].contains(kind))
              FutureBuilder<Map<String, dynamic>>(
                future: files,
                builder: (_, snapshot) {
                  if (snapshot.hasError) return Text('${snapshot.error}');
                  final rows = (snapshot.data?['files'] as List? ?? [])
                      .whereType<Map>()
                      .where((r) => (r['version_no'] as num? ?? 0) > 0)
                      .toList();
                  return DropdownButtonFormField<String>(
                    key: ValueKey(projectId),
                    initialValue: fileId,
                    isExpanded: true,
                    decoration: InputDecoration(labelText: 'سند مبنا'.tr),
                    items: [
                      for (final f in rows)
                        DropdownMenuItem(
                          value: '${f['id']}',
                          child: Text(
                            '${f['path']} · v${f['version_no']}',
                            overflow: TextOverflow.ellipsis,
                          ),
                        ),
                    ],
                    onChanged: saving
                        ? null
                        : (id) => setState(() {
                            fileId = id;
                            fileVersion =
                                (rows.firstWhere(
                                          (f) => f['id'] == id,
                                        )['version_no']
                                        as num)
                                    .toInt();
                          }),
                  );
                },
              ),
            if (kind != 'brief')
              TextField(
                controller: prompt,
                minLines: 3,
                maxLines: 8,
                decoration: InputDecoration(
                  labelText: 'دستور یا توضیح تکمیلی'.tr,
                ),
              ),
            if (kind == 'brief')
              Text('خلاصه از وضعیت و منابع فعلی پروژه ساخته می‌شود.'.tr),
            SwitchListTile(
              value: localOnly,
              title: Text('فقط مدل محلی'.tr),
              onChanged: saving ? null : (v) => setState(() => localOnly = v),
            ),
          ],
        ),
      ),
    ),
    actions: [
      TextButton(
        onPressed: saving ? null : () => Navigator.pop(context),
        child: Text('لغو'.tr),
      ),
      FilledButton(
        onPressed: saving ? null : _save,
        child: Text('ثبت در صف'.tr),
      ),
    ],
  );
}
