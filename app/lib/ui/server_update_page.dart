import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import 'common.dart';

/// Server self-update (admins): the newest public release on GitHub, its notes (features and fixes), and the
/// admin's choice: update now, later, or roll back; and the switches for automatic installation and for updating
/// through a connected AI.
class ServerUpdatePage extends StatefulWidget {
  const ServerUpdatePage({super.key});
  @override
  State<ServerUpdatePage> createState() => _ServerUpdatePageState();
}

class _ServerUpdatePageState extends State<ServerUpdatePage> {
  Map<String, dynamic>? st;
  String? error;
  bool busy = false;

  @override
  void initState() {
    super.initState();
    _load(force: false);
  }

  Future<void> _load({required bool force}) async {
    final api = context.read<Api>();
    setState(() => busy = true);
    try {
      final r = force ? await api.post('/api/server/update/check', {}) : await api.get('/api/server/update');
      // never checked yet: ask GitHub once
      final again = !force && r['checked_at'] == null ? await api.post('/api/server/update/check', {}) : r;
      if (mounted) {
        setState(() {
          st = again;
          error = null;
        });
      }
    } catch (e) {
      if (mounted) setState(() => error = e is ApiException ? e.message : '$e');
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _apply() async {
    final latest = (st!['latest'] as Map).cast<String, dynamic>();
    final go = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('به‌روزرسانی سرور'.tr),
        content: Text('سرور به نسخهٔ {0} به‌روز شود؟ از کد فعلی پشتیبان گرفته می‌شود و تنظیمات و فایل‌ها دست نمی‌خورند.'.trArgs([latest['version']])),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('انصراف'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('به‌روزرسانی'.tr)),
        ],
      ),
    );
    if (go != true || !mounted) return;
    final api = context.read<Api>();
    setState(() => busy = true);
    try {
      final r = await api.post('/api/server/update/apply', {'version': latest['version']},
          timeout: const Duration(minutes: 10));
      if (mounted) toast(context, 'سرور به نسخهٔ {0} به‌روز شد'.trArgs([r['to']]));
    } catch (e) {
      if (mounted) toast(context, 'به‌روزرسانی ناموفق: {0}'.trArgs([e is ApiException ? e.message : e]));
    }
    if (mounted) await _load(force: false);
  }

  Future<void> _rollback() async {
    final go = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('بازگشت به نسخهٔ قبلی'.tr),
        content: Text('کد سرور از آخرین پشتیبان برگردانده شود؟'.tr),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('انصراف'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('بازگشت'.tr)),
        ],
      ),
    );
    if (go != true || !mounted) return;
    final api = context.read<Api>();
    try {
      await api.post('/api/server/update/rollback', {}, timeout: const Duration(minutes: 5));
      if (mounted) toast(context, 'نسخهٔ قبلی برگردانده شد'.tr);
    } catch (e) {
      if (mounted) toast(context, 'به‌روزرسانی ناموفق: {0}'.trArgs([e is ApiException ? e.message : e]));
    }
    if (mounted) await _load(force: false);
  }

  Future<void> _set(String key, bool on) async {
    setState(() => busy = true);
    try {
      final r = await context.read<Api>().post('/api/server/update/settings', {key: on});
      if (mounted) setState(() => st = r);
    } catch (e) {
      if (mounted) toast(context, 'ذخیره نشد: {0}'.trArgs([e is ApiException ? e.message : e]));
    }
    if (mounted) setState(() => busy = false);
  }

  Future<void> _later() async {
    final latest = (st!['latest'] as Map).cast<String, dynamic>();
    try {
      final r = await context.read<Api>().post('/api/server/update/dismiss', {'version': latest['version']});
      if (mounted) setState(() => st = r);
    } catch (_) {}
  }

  @override
  Widget build(BuildContext context) {
    final s = st;
    final latest = (s?['latest'] as Map?)?.cast<String, dynamic>();
    final req = (s?['requirements'] as Map?)?.cast<String, dynamic>() ?? const {};
    final last = (s?['last_apply'] as Map?)?.cast<String, dynamic>();
    return Scaffold(
      appBar: AppBar(
        title: Text('به‌روزرسانی سرور'.tr),
        actions: [
          IconButton(
            tooltip: 'بررسی دوباره'.tr,
            onPressed: busy ? null : () => _load(force: true),
            icon: const Icon(Icons.refresh),
          ),
        ],
      ),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          if (busy) const LinearProgressIndicator(),
          if (error != null) Text(error!, style: TextStyle(color: Theme.of(context).colorScheme.error)),
          if (s != null) ...[
            ListTile(
              leading: const Icon(Icons.dns_outlined),
              title: Text('نسخهٔ فعلی سرور: {0}'.trArgs([s['current']])),
              subtitle: Text([
                'منبع: گیت‌هاب {0}'.trArgs([s['repo']]),
                if (s['checked_at'] != null) 'آخرین بررسی: {0}'.trArgs([relTime((s['checked_at'] as num).toInt())]),
              ].join('\n')),
            ),
            if (s['is_server_admin'] == true && s['auto_install'] != null) ...[
              SwitchListTile(
                secondary: const Icon(Icons.autorenew),
                title: Text('نصب خودکار نسخه‌های جدید'.tr),
                subtitle: Text('نسخهٔ جدید گیت‌هاب با پشتیبان‌گیری نصب می‌شود؛ اگر اجرا نشود نسخهٔ قبلی برمی‌گردد.'.tr),
                value: s['auto_install'] == true,
                onChanged: busy ? null : (v) => _set('auto', v),
              ),
              SwitchListTile(
                secondary: const Icon(Icons.smart_toy_outlined),
                title: Text('به‌روزرسانی با کانکتور هوش مصنوعی'.tr),
                subtitle: Text('هوش مصنوعی متصل به حساب مالک یا مدیر با درخواست شما سرور را به‌روز می‌کند.'.tr),
                value: s['connector_update'] == true,
                onChanged: busy ? null : (v) => _set('connector', v),
              ),
            ],
            if (s['running'] == true)
              ListTile(leading: const Icon(Icons.hourglass_top), title: Text('به‌روزرسانی در حال اجراست…'.tr)),
            if (s['last_error'] != null)
              ListTile(
                leading: const Icon(Icons.error_outline, color: Colors.orange),
                title: Text('آخرین تلاش برای نصب ناموفق بود'.tr),
                subtitle: Text('${(s['last_error'] as Map)['error']}'),
              ),
            if (s['error'] != null)
              ListTile(
                leading: const Icon(Icons.cloud_off, color: Colors.orange),
                title: Text('بررسی گیت‌هاب ناموفق بود'.tr),
                subtitle: Text('${s['error']}'),
              ),
            if (s['available'] == true && latest != null) ...[
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('نسخهٔ جدید: {0}'.trArgs([latest['version']]), style: Theme.of(context).textTheme.titleMedium),
                      if ('${latest['published_at'] ?? ''}'.isNotEmpty)
                        Text('${latest['published_at']}'.split('T').first, style: Theme.of(context).textTheme.bodySmall),
                      const SizedBox(height: 12),
                      Text('قابلیت‌های جدید و رفع اشکال‌ها'.tr, style: Theme.of(context).textTheme.titleSmall),
                      const SizedBox(height: 6),
                      SelectableText('${latest['notes'] ?? ''}'.trim().isEmpty ? 'یادداشتی برای این نسخه نیست.'.tr : '${latest['notes']}'),
                      const SizedBox(height: 16),
                      if (s['is_server_admin'] != true)
                        Text('فقط مالک یا مدیر فضای کاری‌ای که سرور را نصب کرده می‌تواند آن را به‌روز کند.'.tr)
                      else if (s['can_apply'] != true)
                        Text('این سرور نمی‌تواند خودش را به‌روز کند ({0}). بستهٔ TaskMAN-server.zip را از صفحهٔ انتشار دستی نصب کنید.'.trArgs([req.entries.where((e) => e.value != true).map((e) => e.key).join('، ')]))
                      else
                        Wrap(spacing: 8, runSpacing: 8, children: [
                          FilledButton.icon(
                            onPressed: busy ? null : _apply,
                            icon: const Icon(Icons.system_update_alt),
                            label: Text('به‌روزرسانی'.tr),
                          ),
                          if (s['dismissed'] != true)
                            OutlinedButton(onPressed: busy ? null : _later, child: Text('بعداً'.tr)),
                        ]),
                    ],
                  ),
                ),
              ),
            ] else if (s['error'] == null)
              ListTile(leading: const Icon(Icons.check_circle, color: Colors.green), title: Text('سرور به‌روز است'.tr)),
            if (last != null)
              ListTile(
                leading: const Icon(Icons.history),
                title: Text(last['to'] != null
                    ? 'آخرین به‌روزرسانی: {0} ← {1}'.trArgs([last['from'], last['to']])
                    : 'آخرین بازگشت: {0}'.trArgs([last['rolled_back_to']])),
                subtitle: Text('${last['by'] ?? ''} · ${relTime((last['at'] as num?)?.toInt())}'),
              ),
            if (s['rollback'] != null && s['is_server_admin'] == true)
              ListTile(
                leading: const Icon(Icons.restore),
                title: Text('بازگشت به نسخهٔ قبلی'.tr),
                subtitle: Text('${(s['rollback'] as Map)['file']}'),
                onTap: busy ? null : _rollback,
              ),
          ],
        ],
      ),
    );
  }
}

/// On start: tell an admin once per app run that a newer server release is out (unless they chose "later").
class ServerUpdateNotice {
  static bool _shown = false;

  static Future<void> offer(BuildContext context, Api api) async {
    if (_shown || !api.loggedIn) return;
    Map<String, dynamic> s;
    try {
      s = await api.get('/api/server/update');
    } catch (_) {
      return; // not an admin, or an older server
    }
    final latest = (s['latest'] as Map?)?.cast<String, dynamic>();
    if (s['available'] != true || s['dismissed'] == true || latest == null || !context.mounted) return;
    _shown = true;
    final notes = '${latest['notes'] ?? ''}'.trim();
    final open = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('نسخهٔ جدید سرور TaskMAN'.tr),
        content: SingleChildScrollView(
          child: Text([
            'نسخهٔ {0} منتشر شده است (نسخهٔ فعلی سرور: {1}).'.trArgs([latest['version'], s['current']]),
            if (notes.isNotEmpty) '\n${notes.length > 1200 ? '${notes.substring(0, 1200)}…' : notes}',
          ].join('\n')),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('بعداً'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('جزئیات و به‌روزرسانی'.tr)),
        ],
      ),
    );
    if (open == true && context.mounted) {
      await Navigator.push(context, MaterialPageRoute(builder: (_) => const ServerUpdatePage()));
    }
  }
}
