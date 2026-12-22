import 'package:flutter/foundation.dart' show kIsWeb, defaultTargetPlatform, TargetPlatform;
import 'package:flutter/material.dart';
import 'package:ota_update/ota_update.dart';
import 'package:package_info_plus/package_info_plus.dart';

import 'api.dart';
import 'ui/common.dart';
import 'l10n.dart';

/// The Android app follows its TaskMAN server: when the server's version rises, the app offers the APK of that
/// version. It downloads from its own server first (public/downloads/TaskMAN.apk); when the server has none, or the
/// download fails, from the public GitHub release of the same version (apk_url / fallback_url of /api/app/version).
class AppUpdater {
  static int _asked = 0; // the build offered last: a later server update is offered again in the same run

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
    if (!supported || !api.loggedIn) return;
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
    final build = (v['build'] as num?)?.toInt() ?? 0;
    if (!manual && build == _asked) return;
    _asked = build;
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
    final sources = <(String, String?)>[
      (v['apk_url'] as String, v['sha256'] as String?),
      if ((v['fallback_url'] ?? '').toString().isNotEmpty) (v['fallback_url'] as String, v['fallback_sha256'] as String?),
    ];
    _download(progress, sources, 0);
  }

  static void _download(ValueNotifier<String> progress, List<(String, String?)> sources, int i) {
    final (url, sha) = sources[i];
    final fromGithub = url.contains('github');
    try {
      OtaUpdate()
          .execute(url, destinationFilename: 'TaskMAN.apk', sha256checksum: (sha == null || sha.isEmpty) ? null : sha)
          .listen((e) {
        if ((e.status == OtaStatus.DOWNLOAD_ERROR || e.status == OtaStatus.CHECKSUM_ERROR) && i + 1 < sources.length) {
          progress.value = 'دریافت از سرور ناموفق بود؛ دریافت از گیت‌هاب…'.tr;
          _download(progress, sources, i + 1);
          return;
        }
        switch (e.status) {
          case OtaStatus.DOWNLOADING:
            final pct = faDigits(e.value ?? '0');
            progress.value = fromGithub ? 'در حال دریافت از گیت‌هاب… {0}٪'.trArgs([pct]) : 'در حال دریافت… {0}٪'.trArgs([pct]);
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
