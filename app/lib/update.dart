import 'package:flutter/foundation.dart' show kIsWeb, defaultTargetPlatform, TargetPlatform;
import 'package:flutter/material.dart';
import 'package:ota_update/ota_update.dart';
import 'package:package_info_plus/package_info_plus.dart';

import 'api.dart';
import 'ui/common.dart';
import 'l10n.dart';

/// The Android app updates itself from the TaskMAN server: when the server is upgraded it carries the new APK
/// (public/downloads/TaskMAN.apk + version.json), and the app offers to install it.
class AppUpdater {
  static bool _asked = false;

  static bool get supported => !kIsWeb && defaultTargetPlatform == TargetPlatform.android;

  /// Returns the server's newer version, or null.
  static Future<Map<String, dynamic>?> check(Api api) async {
    if (!supported) return null;
    final info = await PackageInfo.fromPlatform();
    final mine = int.tryParse(info.buildNumber) ?? 0;
    final r = await api.get('/api/app/version');
    if (r['available'] != true) return null;
    final build = (r['build'] as num?)?.toInt() ?? 0;
    return build > mine ? {...r, 'current': info.version} : null;
  }

  /// On start / resume: offer the update once per app run.
  static Future<void> offer(BuildContext context, Api api, {bool manual = false}) async {
    if (!supported || (_asked && !manual) || !api.loggedIn) return;
    Map<String, dynamic>? v;
    try {
      v = await check(api);
    } catch (_) {
      if (manual && context.mounted) toast(context, 'دسترسی به سرور برای بررسی نسخه ممکن نشد'.tr);
      return;
    }
    if (!context.mounted) return;
    if (v == null) {
      if (manual) toast(context, 'برنامه به‌روز است'.tr);
      return;
    }
    _asked = true;
    final go = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('نسخهٔ جدید TaskMAN'.tr),
        content: Text([
          'نسخهٔ {0} روی سرور آماده است (نسخهٔ فعلی: {1}).'.trArgs([v!['version'], v['current']]),
          if ((v['notes'] ?? '').toString().isNotEmpty) '\n${v['notes']}',
          '\nحجم: {0} — داده‌ها حفظ می‌شوند.'.trArgs([fileSize((v['size'] as num?)?.toInt() ?? 0)]),
        ].join('\n')),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('بعداً'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('به‌روزرسانی'.tr)),
        ],
      ),
    );
    if (go == true && context.mounted) await _install(context, v);
  }

  static Future<void> _install(BuildContext context, Map<String, dynamic> v) async {
    final progress = ValueNotifier<String>('در حال دریافت…'.tr);
    showDialog(
      context: context,
      barrierDismissible: false,
      builder: (ctx) => AlertDialog(
        content: ValueListenableBuilder(
          valueListenable: progress,
          builder: (_, s, _) => Row(children: [
            const SizedBox(width: 24, height: 24, child: CircularProgressIndicator(strokeWidth: 2)),
            const SizedBox(width: 16),
            Expanded(child: Text(s)),
          ]),
        ),
        actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: Text('پنهان کردن'.tr))],
      ),
    );
    try {
      OtaUpdate()
          .execute(v['apk_url'] as String,
              destinationFilename: 'TaskMAN.apk', sha256checksum: (v['sha256'] as String?)?.isEmpty == true ? null : v['sha256'] as String?)
          .listen((e) {
        switch (e.status) {
          case OtaStatus.DOWNLOADING:
            progress.value = 'در حال دریافت… {0}٪'.trArgs([faDigits(e.value ?? '0')]);
          case OtaStatus.INSTALLING:
          case OtaStatus.INSTALLATION_DONE:
            progress.value = 'نصب…'.tr;
          case OtaStatus.PERMISSION_NOT_GRANTED_ERROR:
            progress.value = 'اجازهٔ نصب برنامه داده نشد (تنظیمات ← نصب برنامه‌های ناشناس برای TaskMAN).'.tr;
          default:
            progress.value = 'به‌روزرسانی ناموفق: {0} {1}'.trArgs([e.status.name, e.value ?? '']);
        }
      });
    } catch (e) {
      progress.value = 'به‌روزرسانی ناموفق: {0}'.trArgs([e]);
    }
  }
}
