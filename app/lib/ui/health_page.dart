import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import 'common.dart';

/// One row of GET /api/health.
class HealthCheck {
  final String id, label, status, detail;
  final int? at;
  HealthCheck({required this.id, required this.label, required this.status, required this.detail, this.at});

  factory HealthCheck.fromJson(Map<String, dynamic> m) => HealthCheck(
    id: '${m['id'] ?? ''}',
    label: '${m['label'] ?? m['id'] ?? ''}',
    status: const ['ok', 'warn', 'error'].contains(m['status']) ? m['status'] as String : 'warn',
    detail: '${m['detail'] ?? ''}',
    at: (m['at'] is num) ? (m['at'] as num).toInt() : int.tryParse('${m['at'] ?? ''}'),
  );
}

/// Fetches the health checks (admin only on the server). Uses the existing Api client; no new endpoints in api.dart.
Future<List<HealthCheck>> fetchHealth(Api api) async {
  final r = await api.get('/api/health');
  return [
    for (final c in (r['checks'] as List? ?? const []))
      if (c is Map) HealthCheck.fromJson(c.cast<String, dynamic>()),
  ];
}

Color healthColor(String status) => switch (status) {
  'ok' => Colors.green,
  'error' => Colors.red,
  _ => Colors.orange,
};

IconData healthIcon(String status) => switch (status) {
  'ok' => Icons.check_circle,
  'error' => Icons.error,
  _ => Icons.warning_amber,
};

/// System health for admins: cron, bots, mail, storages, reminders, schema, PHP, disk, errors, app version.
class HealthPage extends StatefulWidget {
  const HealthPage({super.key});
  @override
  State<HealthPage> createState() => _HealthPageState();
}

class _HealthPageState extends State<HealthPage> {
  late Future<List<HealthCheck>> future;

  @override
  void initState() {
    super.initState();
    future = fetchHealth(context.read<Api>());
  }

  Future<void> _refresh() async {
    final f = fetchHealth(context.read<Api>());
    setState(() => future = f);
    try {
      await f;
    } catch (_) {}
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text('سلامت سیستم'.tr),
        actions: [IconButton(tooltip: 'به‌روزرسانی'.tr, icon: const Icon(Icons.refresh), onPressed: _refresh)],
      ),
      body: RefreshIndicator(
        onRefresh: _refresh,
        child: FutureBuilder<List<HealthCheck>>(
          future: future,
          builder: (context, s) {
            if (s.connectionState != ConnectionState.done) return const Center(child: CircularProgressIndicator());
            if (s.hasError) {
              return ListView(children: [
                EmptyHint(
                  'دریافت وضعیت ممکن نشد: {0}'.trArgs([s.error is ApiException ? (s.error as ApiException).message : '${s.error}']),
                  icon: Icons.cloud_off,
                ),
              ]);
            }
            final list = s.data ?? const [];
            if (list.isEmpty) return ListView(children: [EmptyHint('گزارشی دریافت نشد.'.tr)]);
            final errors = list.where((c) => c.status == 'error').length;
            final warns = list.where((c) => c.status == 'warn').length;
            final overall = errors > 0 ? 'error' : (warns > 0 ? 'warn' : 'ok');
            return Center(
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 900),
                child: ListView(
                  physics: const AlwaysScrollableScrollPhysics(),
                  padding: const EdgeInsets.all(12),
                  children: [
                    Card(
                      color: healthColor(overall).withValues(alpha: 0.12),
                      child: ListTile(
                        leading: Icon(healthIcon(overall), color: healthColor(overall), size: 36),
                        title: Text(
                          overall == 'ok' ? 'همه‌چیز سالم است'.tr : 'نیاز به بررسی'.tr,
                          style: Theme.of(context).textTheme.titleMedium,
                        ),
                        subtitle: Text(
                          '{0} سالم · {1} هشدار · {2} خطا'.trArgs([
                            faDigits(list.length - errors - warns),
                            faDigits(warns),
                            faDigits(errors),
                          ]),
                        ),
                      ),
                    ),
                    for (final c in [...list]..sort((a, b) => _rank(a.status) - _rank(b.status)))
                      Card(
                        child: ListTile(
                          leading: Icon(healthIcon(c.status), color: healthColor(c.status)),
                          title: Text(c.label),
                          subtitle: Text(
                            [if (c.detail.isNotEmpty) c.detail, if (c.at != null && c.at! > 0) relTime(c.at)].join('\n'),
                          ),
                          isThreeLine: c.detail.length > 60,
                        ),
                      ),
                  ],
                ),
              ),
            );
          },
        ),
      ),
    );
  }

  static int _rank(String s) => switch (s) {
    'error' => 0,
    'warn' => 1,
    _ => 2,
  };
}
