import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import 'common.dart';

/// 2.1 «ساماندهی پرونده»: the server proposes a plan (moves to the official layout, merging revisions and sheets into
/// their document, helper files to the AI workspace, duplicates hidden). The manager picks items and applies them;
/// nothing is deleted and the whole plan can be undone.
class ReorganizePage extends StatefulWidget {
  const ReorganizePage({super.key, required this.projectId, this.projectName});
  final String projectId;
  final String? projectName;
  @override
  State<ReorganizePage> createState() => _ReorganizePageState();
}

/// Persian labels of plan actions; unknown actions show their raw name.
String reorganizeActionLabel(String a) => switch (a) {
  'move' => 'انتقال به مسیر استاندارد'.tr,
  'merge_revision' => 'تبدیل به نسخهٔ قبلی همان سند'.tr,
  'attach_part' => 'پیوستن به سند (فرمت دیگر یا شیت)'.tr,
  'to_workspace' => 'انتقال به فضای کار AI'.tr,
  'dedupe' => 'نسخهٔ تکراری (پنهان می‌شود)'.tr,
  'set_identity' => 'ثبت کد و دیسیپلین مدرک'.tr,
  'manual' => 'نیاز به بررسی دستی'.tr,
  'rename' => 'تغییر نام'.tr,
  'version' => 'تبدیل به نسخهٔ جدید سند'.tr,
  'merge' => 'ادغام در سند'.tr,
  'part' => 'پیوستن به سند (فرمت دیگر یا شیت)'.tr,
  'workspace' || 'helper' => 'انتقال به فضای کار AI'.tr,
  'duplicate' => 'نسخهٔ تکراری (پنهان می‌شود)'.tr,
  'categorize' => 'تعیین دسته'.tr,
  'code' => 'ثبت کد مدرک'.tr,
  'keep' => 'بدون تغییر'.tr,
  _ => a,
};

IconData _actionIcon(String a) => switch (a) {
  'move' || 'rename' => Icons.drive_file_move_outline,
  'merge_revision' => Icons.merge_type,
  'attach_part' => Icons.layers_outlined,
  'to_workspace' => Icons.smart_toy_outlined,
  'dedupe' => Icons.copy_all_outlined,
  'set_identity' => Icons.label_outline,
  'manual' => Icons.back_hand_outlined,
  'version' || 'merge' => Icons.merge_type,
  'part' => Icons.layers_outlined,
  'workspace' || 'helper' => Icons.smart_toy_outlined,
  'duplicate' => Icons.copy_all_outlined,
  'categorize' || 'code' => Icons.label_outline,
  _ => Icons.tune,
};

class _ReorganizePageState extends State<ReorganizePage> {
  Future<Map<String, dynamic>>? plan;
  String? planId;
  final selected = <String>{};
  bool busy = false;
  Map<String, dynamic>? result;
  bool undone = false;

  Api get api => context.read<Api>();

  @override
  void initState() {
    super.initState();
    _preview();
  }

  void _preview() {
    setState(() {
      result = null;
      undone = false;
      plan = api
          .tool('reorganize_preview', {'project_id': widget.projectId})
          .then((r) {
            if (mounted) {
              setState(() {
                planId = r['plan_id']?.toString();
                selected
                  ..clear()
                  ..addAll(_items(r).map((i) => '${i['id']}'));
              });
            }
            return r;
          });
    });
  }

  static List<Map<String, dynamic>> _items(Map<String, dynamic> r) =>
      (r['items'] is List ? r['items'] as List : const [])
          .whereType<Map>()
          .map((m) => m.cast<String, dynamic>())
          .toList();

  static String _label(String a) => reorganizeActionLabel(a);

  static String _target(Object? to) {
    if (to is Map) return '${to['path'] ?? to['doc_code'] ?? to['id'] ?? ''}';
    return '${to ?? ''}';
  }

  Future<void> _apply() async {
    if (planId == null || selected.isEmpty) return;
    setState(() => busy = true);
    try {
      final r = await api.tool('reorganize_apply', {
        'project_id': widget.projectId,
        'plan_id': planId,
        'item_ids': selected.toList(),
      });
      if (mounted) setState(() => result = r);
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _undo() async {
    if (planId == null) return;
    final sure = await confirm(
      context,
      'همهٔ تغییرات این ساماندهی برگردانده شود؟'.tr,
      ok: 'بازگردانی'.tr,
    );
    if (!sure || !mounted) return;
    setState(() => busy = true);
    try {
      final r = await api.tool('reorganize_undo', {
        'project_id': widget.projectId,
        'plan_id': planId,
      });
      if (!mounted) return;
      setState(() => undone = true);
      toast(
        context,
        'بازگردانی شد: {0} مورد'.trArgs([
          faDigits(r['undone'] ?? r['restored'] ?? r['count'] ?? 0),
        ]),
      );
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Widget _info() => Card(
    margin: const EdgeInsets.fromLTRB(12, 12, 12, 4),
    child: ListTile(
      leading: const Icon(Icons.verified_user_outlined, color: Colors.green),
      title: Text('هیچ فایلی حذف نمی‌شود.'.tr),
      subtitle: Text(
        'فایل‌ها فقط جابه‌جا، به سند خودشان وصل یا در فضای کار AI گذاشته می‌شوند. همهٔ نسخه‌ها و تاریخچه می‌مانند و کل کار با «بازگردانی» برمی‌گردد.'
            .tr,
      ),
    ),
  );

  Widget _result() {
    final r = result!;
    final applied = r['applied'];
    final skipped = (r['skipped'] is List ? r['skipped'] as List : const [])
        .whereType<Map>()
        .toList();
    return Card(
      key: const ValueKey('reorganize-result'),
      margin: const EdgeInsets.all(12),
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              undone
                  ? 'تغییرات برگردانده شد.'.tr
                  : '{0} مورد اعمال شد.'.trArgs([
                      faDigits(
                        applied is List ? applied.length : (applied ?? 0),
                      ),
                    ]),
              style: Theme.of(context).textTheme.titleMedium,
            ),
            if (skipped.isNotEmpty) ...[
              const SizedBox(height: 8),
              Text('{0} مورد انجام نشد:'.trArgs([faDigits(skipped.length)])),
              for (final s in skipped.take(50))
                Text(
                  '• ${s['path'] ?? s['id']}: ${s['reason'] ?? ''}',
                  style: Theme.of(context).textTheme.bodySmall,
                ),
            ],
            const SizedBox(height: 12),
            Wrap(
              spacing: 8,
              children: [
                if (!undone)
                  OutlinedButton.icon(
                    onPressed: busy ? null : _undo,
                    icon: const Icon(Icons.undo),
                    label: Text('بازگردانی'.tr),
                  ),
                FilledButton.tonalIcon(
                  onPressed: busy ? null : _preview,
                  icon: const Icon(Icons.refresh),
                  label: Text('بررسی دوباره'.tr),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }

  Widget _plan(Map<String, dynamic> r) {
    final items = _items(r);
    final summary = r['summary'] is Map
        ? (r['summary'] as Map).cast<String, dynamic>()
        : <String, dynamic>{};
    final groups = <String, List<Map<String, dynamic>>>{};
    for (final i in items) {
      (groups['${i['action'] ?? ''}'] ??= []).add(i);
    }
    final actions = {...summary.keys, ...groups.keys}.toList();
    if (items.isEmpty && summary.values.every((v) => (v is num ? v : 0) == 0)) {
      return ListView(
        children: [
          _info(),
          EmptyHint(
            'پرونده مرتب است؛ پیشنهادی برای ساماندهی نیست.'.tr,
            icon: Icons.task_alt,
          ),
        ],
      );
    }
    return ListView(
      padding: const EdgeInsets.only(bottom: 96),
      children: [
        _info(),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
          child: Wrap(
            spacing: 6,
            runSpacing: 6,
            children: [
              for (final a in actions)
                Chip(
                  avatar: Icon(_actionIcon(a), size: 18),
                  label: Text(
                    '${_label(a)}: ${faDigits(summary[a] ?? groups[a]?.length ?? 0)}',
                  ),
                ),
            ],
          ),
        ),
        if (r['has_more'] == true)
          ListTile(
            leading: const Icon(Icons.info_outline),
            title: Text(
              'فهرست کامل نیست؛ بعد از اعمال این بخش، «بررسی دوباره» بقیه را نشان می‌دهد.'
                  .tr,
            ),
          ),
        for (final a in groups.keys) ...[
          _groupHeader(a, groups[a]!),
          for (final i in groups[a]!) _itemTile(i),
        ],
      ],
    );
  }

  Widget _groupHeader(String a, List<Map<String, dynamic>> list) {
    final ids = list.map((i) => '${i['id']}').toSet();
    final n = ids.where(selected.contains).length;
    return CheckboxListTile(
      key: ValueKey('group-$a'),
      tristate: true,
      value: n == 0 ? false : (n == ids.length ? true : null),
      secondary: Icon(_actionIcon(a)),
      title: Text(
        _label(a),
        style: const TextStyle(fontWeight: FontWeight.bold),
      ),
      subtitle: Text(
        '{0} از {1} انتخاب شده'.trArgs([faDigits(n), faDigits(ids.length)]),
      ),
      onChanged: result != null
          ? null
          : (_) => setState(() {
              if (n == ids.length) {
                selected.removeAll(ids);
              } else {
                selected.addAll(ids);
              }
            }),
    );
  }

  Widget _itemTile(Map<String, dynamic> i) {
    final id = '${i['id']}';
    final to = _target(i['to']);
    return CheckboxListTile(
      key: ValueKey('item-$id'),
      dense: true,
      contentPadding: const EdgeInsetsDirectional.only(start: 40, end: 16),
      value: selected.contains(id),
      onChanged: result != null
          ? null
          : (v) => setState(
              () => v == true ? selected.add(id) : selected.remove(id),
            ),
      title: Text(
        '${i['path'] ?? ''}',
        textDirection: TextDirection.ltr,
        maxLines: 2,
        overflow: TextOverflow.ellipsis,
      ),
      subtitle: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          if (to.isNotEmpty)
            Text(
              '← $to',
              textDirection: TextDirection.ltr,
              maxLines: 2,
              overflow: TextOverflow.ellipsis,
            ),
          if ((i['reason'] ?? '') != '')
            Text(
              '${i['reason']}',
              style: Theme.of(context).textTheme.bodySmall,
            ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text(
        widget.projectName == null
            ? 'ساماندهی پرونده'.tr
            : 'ساماندهی پرونده — {0}'.trArgs([widget.projectName]),
      ),
      actions: [
        IconButton(
          tooltip: 'بررسی دوباره'.tr,
          icon: const Icon(Icons.refresh),
          onPressed: busy ? null : _preview,
        ),
      ],
    ),
    body: Column(
      children: [
        if (busy) const LinearProgressIndicator(),
        Expanded(
          child: FutureBuilder<Map<String, dynamic>>(
            future: plan,
            builder: (_, s) {
              if (s.hasError) {
                final e = s.error;
                return EmptyHint(
                  e is ApiException && e.status == 403
                      ? 'ساماندهی پرونده فقط برای مدیر پروژه است.'.tr
                      : 'پیشنهاد ساماندهی دریافت نشد: {0}'.trArgs([e]),
                  icon: Icons.cloud_off,
                );
              }
              if (!s.hasData) {
                return const Center(child: CircularProgressIndicator());
              }
              if (result != null) {
                return ListView(children: [_info(), _result()]);
              }
              return _plan(s.data!);
            },
          ),
        ),
      ],
    ),
    bottomNavigationBar: result == null && planId != null
        ? SafeArea(
            child: Padding(
              padding: const EdgeInsets.all(12),
              child: FilledButton.icon(
                key: const ValueKey('reorganize-apply'),
                onPressed: busy || selected.isEmpty ? null : _apply,
                icon: const Icon(Icons.auto_fix_high),
                label: Text('اعمال ({0})'.trArgs([faDigits(selected.length)])),
              ),
            ),
          )
        : null,
  );
}
