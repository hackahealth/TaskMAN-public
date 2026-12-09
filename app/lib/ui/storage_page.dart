import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import 'common.dart';
import 'storage_places_page.dart';
import '../l10n.dart';

/// Storage report from the server: per project the files (latest versions), old versions, deleted files still on
/// disk and task attachments, plus totals and free disk space.
class StoragePage extends StatefulWidget {
  const StoragePage({super.key, this.projectId});
  final String? projectId;
  @override
  State<StoragePage> createState() => _StoragePageState();
}

class _StoragePageState extends State<StoragePage> {
  late Future<Map<String, dynamic>> future;

  @override
  void initState() {
    super.initState();
    future = context.read<Api>().tool('storage_report', {'project_id': ?widget.projectId});
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text('گزارش فضای ذخیره‌سازی'.tr)),
      body: FutureBuilder(
        future: future,
        builder: (_, s) {
          if (s.hasError) return EmptyHint('گزارش در دسترس نیست (اتصال به سرور لازم است): {0}'.trArgs([s.error]), icon: Icons.cloud_off);
          if (!s.hasData) return const Center(child: CircularProgressIndicator());
          final r = s.data!;
          final projects = ((r['projects'] ?? []) as List).cast<Map<String, dynamic>>();
          final tot = (r['totals'] ?? {}) as Map<String, dynamic>;
          final free = r['disk_free_bytes'];
          return ListView(padding: const EdgeInsets.all(12), children: [
            if (widget.projectId != null)
              ProjectStorageCard(projectId: widget.projectId!)
            else
              Card(
                child: ListTile(
                  leading: const Icon(Icons.cloud_sync_outlined),
                  title: Text('محل نگهداری فایل‌ها'.tr),
                  subtitle: Text('لپ‌تاپ، FTP، WebDAV، S3، Google Drive، Dropbox — برای هر پروژه جدا'.tr),
                  trailing: const Icon(Icons.chevron_left),
                  onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const StoragePlacesPage())),
                ),
              ),
            Card(
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text('مجموع: {0}'.trArgs([_sz(tot['total_bytes'])]), style: Theme.of(context).textTheme.titleMedium),
                  const SizedBox(height: 6),
                  _row('فایل‌ها (آخرین نسخه)'.tr, tot['files'], tot['latest_bytes']),
                  _row('نسخه‌های قدیمی'.tr, tot['old_versions'], tot['old_bytes']),
                  _row('فایل‌های حذف‌شده (روی دیسک)'.tr, tot['deleted_files'], tot['deleted_bytes']),
                  _row('پیوست تسک‌ها'.tr, tot['attachments'], tot['attachment_bytes']),
                  if (free != null) Text('فضای آزاد دیسک سرور: {0}'.trArgs([_sz(free)])),
                ]),
              ),
            ),
            for (final p in projects)
              ExpansionTile(
                title: Text((p['name'] ?? 'بدون پروژه'.tr).toString()),
                subtitle: Text('{0} فایل · {1}'.trArgs([faDigits(_n(p['files'])), _sz(_n(p['latest_bytes']) + _n(p['old_bytes']) + _n(p['deleted_bytes']))])),
                children: [
                  Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      _row('آخرین نسخه‌ها'.tr, p['files'], p['latest_bytes']),
                      _row('نسخه‌های قدیمی'.tr, p['old_versions'], p['old_bytes']),
                      _row('حذف‌شده‌ها'.tr, p['deleted_files'], p['deleted_bytes']),
                    ]),
                  ),
                ],
              ),
          ]);
        },
      ),
    );
  }

  static int _n(Object? v) => v is num ? v.toInt() : int.tryParse('$v') ?? 0;
  static String _sz(Object? v) => fileSize(_n(v));
  Widget _row(String label, Object? count, Object? bytes) =>
      Padding(padding: const EdgeInsets.symmetric(vertical: 2), child: Text('$label: ${faDigits(_n(count))} · ${_sz(bytes)}'));
}
