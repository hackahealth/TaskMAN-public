import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:url_launcher/url_launcher.dart';

import '../api.dart';
import 'common.dart';
import '../l10n.dart';

Map<String, String> get storageKinds => {
  'agent': 'رایانهٔ من (لپ‌تاپ / کامپیوتر)'.tr,
  'ftp': 'FTP / FTPS (هاست یا سرور دیگر)'.tr,
  'sftp': 'SFTP',
  'webdav': 'WebDAV (Nextcloud، ownCloud، NAS…)'.tr,
  's3': 'فضای ابری S3 (آروان‌کلود، MinIO، AWS…)'.tr,
  'gdrive': 'Google Drive',
  'dropbox': 'Dropbox',
};

const _kindIcons = {
  'agent': Icons.laptop_windows,
  'ftp': Icons.dns_outlined,
  'sftp': Icons.dns_outlined,
  'webdav': Icons.folder_shared_outlined,
  's3': Icons.cloud_outlined,
  'gdrive': Icons.add_to_drive,
  'dropbox': Icons.cloud_queue,
};

/// Fields of each kind: key, label, hint, secret, ltr.
Map<String, List<(String, String, String, bool)>> get _fields => <String, List<(String, String, String, bool)>>{
  'ftp': [
    ('host', 'آدرس سرور'.tr, 'ftp.example.com', false),
    ('port', 'پورت'.tr, '21', false),
    ('user', 'نام کاربری'.tr, '', false),
    ('pass', 'رمز'.tr, '', true),
    ('root', 'پوشه روی سرور'.tr, '/TaskMAN', false),
  ],
  'sftp': [
    ('host', 'آدرس سرور'.tr, 'files.example.com', false),
    ('port', 'پورت'.tr, '22', false),
    ('user', 'نام کاربری'.tr, '', false),
    ('pass', 'رمز'.tr, '', true),
    ('root', 'پوشه روی سرور'.tr, '/home/user/TaskMAN', false),
  ],
  'webdav': [
    ('url', 'نشانی WebDAV'.tr, 'https://cloud.example.com/remote.php/dav/files/USER/TaskMAN', false),
    ('user', 'نام کاربری'.tr, '', false),
    ('pass', 'رمز (یا رمز برنامه)'.tr, '', true),
  ],
  's3': [
    ('endpoint', 'نشانی (endpoint)'.tr, 'https://s3.ir-thr-at1.arvanstorage.ir', false),
    ('region', 'ناحیه (region)'.tr, 'ir-thr-at1', false),
    ('bucket', 'باکت'.tr, '', false),
    ('access_key', 'Access key', '', false),
    ('secret_key', 'Secret key', '', true),
    ('prefix', 'پیشوند مسیر (اختیاری)'.tr, 'TaskMAN', false),
  ],
  'gdrive': [
    ('client_id', 'Client ID', '….apps.googleusercontent.com', false),
    ('client_secret', 'Client secret', '', true),
    ('root', 'نام پوشه در Drive'.tr, 'TaskMAN', false),
  ],
  'dropbox': [
    ('app_key', 'App key', '', false),
    ('app_secret', 'App secret', '', true),
    ('root', 'پوشه در Dropbox'.tr, '/TaskMAN', false),
  ],
  'agent': [],
};

String sizeText(Object? b) => fileSize(b is num ? b.toInt() : int.tryParse('$b') ?? 0);

/// Admin: the places project files can be kept besides this server.
class StoragePlacesPage extends StatefulWidget {
  const StoragePlacesPage({super.key});
  @override
  State<StoragePlacesPage> createState() => _StoragePlacesPageState();
}

class _StoragePlacesPageState extends State<StoragePlacesPage> {
  Map<String, dynamic>? data;
  String? error;
  bool busy = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final d = await context.read<Api>().tool('list_storages');
      if (mounted) setState(() => (data = d, error = null));
    } on ApiException catch (e) {
      if (mounted) setState(() => error = e.message);
    } catch (_) {
      if (mounted) setState(() => error = 'عدم اتصال به سرور'.tr);
    }
  }

  Future<void> _run(Future<Map<String, dynamic>> Function() f, String done) async {
    setState(() => busy = true);
    try {
      final r = await f();
      if (!mounted) return;
      toast(context, r['ok'] == false ? 'خطا: {0}'.trArgs([r['error'] ?? r['result'] ?? '']) : done);
      await _load();
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final list = ((data?['storages'] ?? []) as List).cast<Map<String, dynamic>>();
    final tt = Theme.of(context).textTheme;
    return Scaffold(
      appBar: AppBar(title: Text('محل نگهداری فایل‌ها'.tr), actions: [IconButton(icon: const Icon(Icons.refresh), onPressed: _load)]),
      floatingActionButton: data == null
          ? null
          : FloatingActionButton.extended(onPressed: _add, icon: const Icon(Icons.add), label: Text('افزودن محل'.tr)),
      body: error != null
          ? EmptyHint(error!, icon: Icons.cloud_off)
          : data == null
              ? const Center(child: CircularProgressIndicator())
              : ListView(padding: const EdgeInsets.fromLTRB(12, 12, 12, 96), children: [
                  if (busy) const LinearProgressIndicator(),
                  Text(
                      ('فایل‌های هر پروژه اول روی همین سرور ذخیره می‌شوند و بعد خودکار به محلی که برای آن پروژه انتخاب کرده‌اید منتقل می‌شوند. ' 'سرور فقط کپی موقت فایل‌های اخیر را نگه می‌دارد. نسخه‌ها، MDL و جستجو همیشه در TaskMAN می‌ماند. ' 'محل هر پروژه را در صفحهٔ پروژه ← فایل‌ها ← «فضای ذخیره‌سازی» انتخاب کنید.').tr,
                      style: tt.bodySmall),
                  const SizedBox(height: 8),
                  Card(
                    child: ListTile(
                      leading: const Icon(Icons.storage),
                      title: Text('کپی موقت روی سرور: {0} از {1} مگابایت'.trArgs([sizeText(data!['cache_bytes']), faDigits(data!['cache_mb'])])),
                      subtitle: Text((data!['returning_to_server'] ?? 0) > 0
                          ? '{0} نسخه در حال برگشت به سرور'.trArgs([faDigits(data!['returning_to_server'])])
                          : 'فایل‌هایی که مدتی باز نشده‌اند از سرور پاک و هنگام نیاز دوباره آورده می‌شوند'.tr),
                      trailing: Wrap(children: [
                        IconButton(tooltip: 'اندازهٔ کپی موقت'.tr, icon: const Icon(Icons.tune), onPressed: _cacheSize),
                        IconButton(
                          tooltip: 'انتقال همین حالا'.tr,
                          icon: const Icon(Icons.sync),
                          onPressed: () => _run(() => context.read<Api>().tool('storage_sync_now'), 'انتقال انجام شد'.tr),
                        ),
                      ]),
                    ),
                  ),
                  if (list.isEmpty)
                    Padding(
                      padding: EdgeInsets.all(24),
                      child: Text('هنوز محلی اضافه نشده؛ همهٔ فایل‌ها روی همین سرور است.'.tr, textAlign: TextAlign.center),
                    ),
                  for (final s in list) _card(s),
                ]),
    );
  }

  Widget _card(Map<String, dynamic> s) {
    final kind = s['kind'] as String;
    final isAgent = kind == 'agent';
    final okNow = isAgent ? s['online'] == true : s['status'] == 'ok';
    final status = isAgent
        ? (s['paired'] != true ? 'وصل نشده'.tr : (s['online'] == true ? 'روشن و وصل'.tr : 'خاموش / بی‌اتصال'.tr))
        : switch (s['status']) { 'ok' => 'سالم'.tr, 'error' => 'خطا'.tr, _ => 'آزموده نشده'.tr };
    final projects = ((s['projects'] ?? []) as List).cast<Map<String, dynamic>>();
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            Icon(_kindIcons[kind] ?? Icons.storage),
            const SizedBox(width: 8),
            Expanded(child: Text('${s['name']}', style: Theme.of(context).textTheme.titleMedium)),
            Chip(
              label: Text(status),
              backgroundColor: okNow ? Colors.green.withValues(alpha: .15) : (s['status'] == 'error' ? Colors.red.withValues(alpha: .15) : null),
            ),
          ]),
          Text(storageKinds[kind] ?? kind, style: Theme.of(context).textTheme.bodySmall),
          if (isAgent && s['computer'] != null)
            Text('${s['computer']}${s['seen_at'] != null ? ' · آخرین اتصال {0}'.trArgs([relTime((s['seen_at'] as num).toInt())]) : ''}'),
          if ((s['signed_in']) == false) Text('هنوز به حساب وصل نشده: «اتصال به حساب» را بزنید.'.tr, style: TextStyle(color: Colors.orange)),
          const SizedBox(height: 4),
          Text(('نگه‌داری‌شده: {0} نسخه ({1})' '{2}').trArgs([faDigits(s['stored_versions']), sizeText(s['stored_bytes']), (s['waiting_versions'] ?? 0) > 0 ? ' · در انتظار انتقال: {0} ({1})'.trArgs([faDigits(s['waiting_versions']), sizeText(s['waiting_bytes'])]) : ''])),
          if (projects.isNotEmpty) Text('پروژه‌ها: {0}'.trArgs([projects.map((p) => p['name']).join('، '.tr)])),
          if ((s['last_error'] ?? s['waiting_error']) != null)
            Text('${s['last_error'] ?? s['waiting_error']}', style: const TextStyle(color: Colors.red, fontSize: 12)),
          Wrap(spacing: 4, children: [
            TextButton.icon(
              icon: const Icon(Icons.network_check, size: 18),
              label: Text('آزمایش'.tr),
              onPressed: () => _run(() => context.read<Api>().tool('test_storage', {'id': s['id']}), 'سالم است'.tr),
            ),
            if (isAgent)
              TextButton.icon(icon: const Icon(Icons.link, size: 18), label: Text('کد اتصال رایانه'.tr), onPressed: () => _pair(s)),
            if (kind == 'gdrive' || kind == 'dropbox')
              TextButton.icon(icon: const Icon(Icons.login, size: 18), label: Text('اتصال به حساب'.tr), onPressed: () => _oauth(s['id'] as int)),
            if (!isAgent) TextButton.icon(icon: const Icon(Icons.edit, size: 18), label: Text('ویرایش'.tr), onPressed: () => _edit(kind, s)),
            TextButton.icon(
              icon: const Icon(Icons.delete_outline, size: 18),
              label: Text('حذف'.tr),
              onPressed: () async {
                if (await confirm(context, '«{0}» حذف شود؟'.trArgs([s['name']]))) {
                  await _run(() => context.read<Api>().tool('delete_storage', {'id': s['id']}), 'حذف شد'.tr);
                }
              },
            ),
          ]),
        ]),
      ),
    );
  }

  Future<void> _cacheSize() async {
    final v = await promptText(context, 'اندازهٔ کپی موقت روی سرور (مگابایت)'.tr, initial: '${data?['cache_mb'] ?? 2048}');
    if (v == null || !mounted) return;
    final n = int.tryParse(v.trim());
    if (n == null) return;
    await _run(() => context.read<Api>().tool('save_settings', {
          'storage': {'cache_mb': n}
        }), 'ذخیره شد'.tr);
  }

  Future<void> _add() async {
    final avail = (data?['available'] ?? {}) as Map;
    final kind = await showDialog<String>(
      context: context,
      builder: (ctx) => SimpleDialog(title: Text('محل جدید'.tr), children: [
        for (final e in storageKinds.entries)
          SimpleDialogOption(
            onPressed: avail[e.key] == false ? null : () => Navigator.pop(ctx, e.key),
            child: ListTile(
              leading: Icon(_kindIcons[e.key]),
              title: Text(e.value),
              subtitle: avail[e.key] == false ? Text('روی این هاست پشتیبانی نمی‌شود'.tr) : null,
              enabled: avail[e.key] != false,
            ),
          ),
      ]),
    );
    if (kind != null && mounted) await _edit(kind, null);
  }

  Future<void> _edit(String kind, Map<String, dynamic>? s) async {
    final cfg = ((s?['config'] ?? {}) as Map).cast<String, dynamic>();
    final name = TextEditingController(text: (s?['name'] ?? (kind == 'agent' ? 'لپ‌تاپ من'.tr : '')) as String);
    final c = {for (final f in _fields[kind]!) f.$1: TextEditingController(text: cfg[f.$1]?.toString() ?? '')};
    var secure = (cfg['secure'] ?? 'none') as String;
    final redirect = '${data?['oauth_redirect'] ?? ''}';
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text(storageKinds[kind]!),
          content: SizedBox(
            width: 460,
            child: SingleChildScrollView(
              child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
                TextField(controller: name, decoration: InputDecoration(labelText: 'نام'.tr)),
                if (kind == 'agent')
                  Padding(
                    padding: EdgeInsets.only(top: 12),
                    child: Text(('بعد از ذخیره یک کد اتصال می‌گیرید. برنامهٔ TaskMAN-Storage را روی رایانه اجرا کنید و نشانی سرور، کد و پوشهٔ ' 'ذخیره را وارد کنید. تا وقتی برنامه روشن است فایل‌های پروژه‌هایی که این محل را دارند روی آن رایانه ذخیره می‌شوند.').tr),
                  ),
                for (final f in _fields[kind]!)
                  TextField(
                    controller: c[f.$1],
                    obscureText: f.$4,
                    textDirection: TextDirection.ltr,
                    decoration: InputDecoration(labelText: f.$2, hintText: f.$3),
                  ),
                if (kind == 'ftp')
                  DropdownButtonFormField<String>(
                    initialValue: secure,
                    decoration: InputDecoration(labelText: 'رمزنگاری'.tr),
                    items: [
                      DropdownMenuItem(value: 'none', child: Text('FTP ساده'.tr)),
                      DropdownMenuItem(value: 'ftps', child: Text('FTPS (TLS)')),
                    ],
                    onChanged: (v) => set(() => secure = v ?? secure),
                  ),
                if (kind == 'gdrive' || kind == 'dropbox') ...[
                  const SizedBox(height: 12),
                  Text(
                      kind == 'gdrive'
                          ? 'در Google Cloud Console یک OAuth client از نوع Web application بسازید، Google Drive API را فعال کنید و این نشانی را در Authorized redirect URIs بگذارید:'.tr
                          : 'در Dropbox App Console یک اپ (Scoped access، App folder یا Full Dropbox) بسازید، دسترسی files.content.write و files.content.read را بدهید و این نشانی را در Redirect URIs بگذارید:'.tr,
                      style: const TextStyle(fontSize: 12)),
                  Row(children: [
                    Expanded(child: SelectableText(redirect, textDirection: TextDirection.ltr, style: const TextStyle(fontSize: 12))),
                    IconButton(
                      icon: const Icon(Icons.copy, size: 18),
                      onPressed: () => Clipboard.setData(ClipboardData(text: redirect)),
                    ),
                  ]),
                ],
              ]),
            ),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('انصراف'.tr)),
            FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('ذخیره'.tr)),
          ],
        ),
      ),
    );
    if (ok != true || !mounted) return;
    final config = <String, dynamic>{
      for (final f in _fields[kind]!)
        if (c[f.$1]!.text.trim().isNotEmpty || s != null) f.$1: f.$1 == 'port' ? (int.tryParse(c[f.$1]!.text.trim()) ?? 0) : c[f.$1]!.text.trim(),
      if (kind == 'ftp') 'secure': secure,
    };
    config.removeWhere((k, v) => k == 'port' && v == 0);
    setState(() => busy = true);
    try {
      final r = await context.read<Api>().tool('save_storage', {
        if (s != null) 'id': s['id'],
        if (s == null) 'kind': kind,
        'name': name.text.trim(),
        'config': config,
      });
      if (!mounted) return;
      await _load();
      if (!mounted) return;
      if (r['pair_code'] != null) {
        await _showPair(r);
      } else if (r['oauth_url'] != null && s == null) {
        await launchUrl(Uri.parse(r['oauth_url'] as String), mode: LaunchMode.externalApplication);
        if (mounted) toast(context, 'بعد از اجازهٔ دسترسی در مرورگر، «آزمایش» را بزنید'.tr);
      } else if (kind != 'agent') {
        await _run(() => context.read<Api>().tool('test_storage', {'id': r['id']}), 'ذخیره و آزمایش شد'.tr);
      }
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _oauth(int id) async {
    try {
      final r = await context.read<Api>().tool('storage_oauth_link', {'id': id});
      await launchUrl(Uri.parse(r['url'] as String), mode: LaunchMode.externalApplication);
      if (mounted) toast(context, 'بعد از اجازهٔ دسترسی در مرورگر، «آزمایش» را بزنید'.tr);
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
  }

  Future<void> _pair(Map<String, dynamic> s) async {
    try {
      final r = await context.read<Api>().tool('storage_pair_code', {'id': s['id']});
      if (mounted) await _showPair(r);
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
  }

  Future<void> _showPair(Map<String, dynamic> r) => showDialog<void>(
        context: context,
        builder: (ctx) => AlertDialog(
          title: Text('اتصال رایانه'.tr),
          content: SizedBox(
            width: 440,
            child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('۱. برنامهٔ TaskMAN-Storage را روی رایانه دانلود و اجرا کنید:'.tr),
              Row(children: [
                Expanded(child: SelectableText('${r['download']}', textDirection: TextDirection.ltr, style: const TextStyle(fontSize: 12))),
                IconButton(icon: const Icon(Icons.download), onPressed: () => launchUrl(Uri.parse('${r['download']}'))),
              ]),
              const SizedBox(height: 8),
              Text('۲. نشانی سرور:'.tr),
              SelectableText('${r['server']}', textDirection: TextDirection.ltr),
              const SizedBox(height: 8),
              Text('۳. کد اتصال ({0} دقیقه اعتبار دارد):'.trArgs([faDigits(r['expires_in_minutes'] ?? 30)])),
              Row(children: [
                SelectableText('${r['pair_code']}',
                    textDirection: TextDirection.ltr, style: const TextStyle(fontSize: 28, fontWeight: FontWeight.bold, letterSpacing: 2)),
                IconButton(
                  icon: const Icon(Icons.copy),
                  onPressed: () => Clipboard.setData(ClipboardData(text: '${r['pair_code']}')),
                ),
              ]),
              const SizedBox(height: 8),
              Text('۴. پوشهٔ ذخیره را انتخاب کنید و «شروع با ویندوز» را تأیید کنید. تا وقتی برنامه روشن است رایانه «روشن و وصل» دیده می‌شود.'.tr,
                  style: TextStyle(fontSize: 12)),
            ]),
          ),
          actions: [FilledButton(onPressed: () => Navigator.pop(ctx), child: Text('بستن'.tr))],
        ),
      );
}

/// A project's storage place: where its files are kept, how many wait to move; change it.
class ProjectStorageCard extends StatefulWidget {
  const ProjectStorageCard({super.key, required this.projectId});
  final String projectId;
  @override
  State<ProjectStorageCard> createState() => _ProjectStorageCardState();
}

class _ProjectStorageCardState extends State<ProjectStorageCard> {
  Map<String, dynamic>? info;
  String? error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final r = await context.read<Api>().tool('get_project_storage', {'project_id': widget.projectId});
      if (mounted) setState(() => info = r);
    } on ApiException catch (e) {
      if (mounted) setState(() => error = e.message);
    } catch (_) {
      if (mounted) setState(() => error = 'عدم اتصال به سرور'.tr);
    }
  }

  Future<void> _change() async {
    final api = context.read<Api>();
    Map<String, dynamic> all;
    try {
      all = await api.tool('list_storages');
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
      return;
    }
    if (!mounted) return;
    final list = ((all['storages'] ?? []) as List).cast<Map<String, dynamic>>();
    final pick = await showDialog<int>(
      context: context,
      builder: (ctx) => SimpleDialog(title: Text('فایل‌های این پروژه کجا نگه‌داری شود؟'.tr), children: [
        SimpleDialogOption(
          onPressed: () => Navigator.pop(ctx, 0),
          child: ListTile(leading: Icon(Icons.dns), title: Text('همین سرور'.tr)),
        ),
        for (final s in list)
          SimpleDialogOption(
            onPressed: () => Navigator.pop(ctx, s['id'] as int),
            child: ListTile(leading: Icon(_kindIcons[s['kind']] ?? Icons.storage), title: Text('${s['name']}'), subtitle: Text(storageKinds[s['kind']] ?? '')),
          ),
        SimpleDialogOption(
          onPressed: () => Navigator.pop(ctx, -1),
          child: ListTile(leading: Icon(Icons.add), title: Text('افزودن محل جدید…'.tr)),
        ),
      ]),
    );
    if (pick == null || !mounted) return;
    if (pick == -1) {
      await Navigator.push(context, MaterialPageRoute(builder: (_) => const StoragePlacesPage()));
      return _load();
    }
    if (!await confirm(context, 'فایل‌های فعلی این پروژه هم در پس‌زمینه به محل جدید منتقل شوند؟ (فایل‌های جدید همیشه به آنجا می‌روند)'.tr,
        ok: 'بله، منتقل شود'.tr)) {
      return;
    }
    try {
      final r = await api.tool('set_project_storage', {'project_id': widget.projectId, 'storage_id': pick});
      if (!mounted) return;
      toast(context, '{0} نسخه در صف انتقال'.trArgs([faDigits(r['versions_to_move'])]));
      await api.tool('storage_sync_now');
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
    await _load();
  }

  @override
  Widget build(BuildContext context) {
    if (error != null) return const SizedBox.shrink();
    if (info == null) return const LinearProgressIndicator();
    final s = info!['storage'] as Map<String, dynamic>?;
    final where = s == null ? 'همین سرور'.tr : '${s['name']} (${storageKinds[s['kind']] ?? s['kind']})';
    return Card(
      child: ListTile(
        leading: Icon(s == null ? Icons.dns : (_kindIcons[s['kind']] ?? Icons.storage)),
        title: Text('محل نگهداری فایل‌ها: {0}'.trArgs([where])),
        subtitle: Text([
          '{0} نسخه ({1})'.trArgs([faDigits(info!['versions']), sizeText(info!['bytes'])]),
          if (s != null) '{0} منتقل شده'.trArgs([faDigits(info!['kept_elsewhere'])]),
          if ((info!['waiting'] ?? 0) > 0) '{0} در انتظار انتقال'.trArgs([faDigits(info!['waiting'])]),
          if (s != null) '{0} کپی موقت روی سرور'.trArgs([faDigits(info!['cached_on_server'])]),
          if (s?['online'] == false) 'رایانه الان خاموش است'.tr,
          if (info!['last_error'] != null) 'خطا: {0}'.trArgs([info!['last_error']]),
        ].join(' · ')),
        trailing: TextButton(onPressed: _change, child: Text('تغییر'.tr)),
      ),
    );
  }
}
