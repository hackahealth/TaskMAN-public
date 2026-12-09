import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import 'common.dart';
import '../l10n.dart';

class KnowledgeSettingsPage extends StatefulWidget {
  const KnowledgeSettingsPage({super.key});
  @override
  State<KnowledgeSettingsPage> createState() => _KnowledgeSettingsPageState();
}

class _KnowledgeSettingsPageState extends State<KnowledgeSettingsPage> {
  final url = TextEditingController(),
      model = TextEditingController(),
      keyText = TextEditingController();
  List<dynamic> agents = [];
  String? error;
  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final api = context.read<Api>();
      final cfg = await api.tool('semantic_settings');
      final models = await api.tool('list_connected_models');
      if (!mounted) return;
      setState(() {
        url.text = cfg['url'] ?? '';
        model.text = cfg['model'] ?? '';
        agents = models['agents'] ?? [];
      });
    } catch (e) {
      if (mounted) setState(() => error = '$e');
    }
  }

  @override
  void dispose() {
    url.dispose();
    model.dispose();
    keyText.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text('حافظه هوشمند و محدودیت مدل‌ها'.tr)),
    body: ListView(
      padding: const EdgeInsets.all(16),
      children: [
        if (error != null) Text(error!),
        Text(
          'جستجوی معنایی از مدل embedding انتخابی شما استفاده می‌کند. متن اسناد برای همین اتصال ارسال می‌شود؛ برای نگهداری داده داخل سازمان، مدل محلی را وارد کنید.'.tr,
        ),
        TextField(
          controller: url,
          textDirection: TextDirection.ltr,
          decoration: InputDecoration(
            labelText: 'آدرس پایه embedding (سازگار با OpenAI)'.tr,
          ),
        ),
        TextField(
          controller: model,
          decoration: InputDecoration(labelText: 'نام مدل embedding'.tr),
        ),
        TextField(
          controller: keyText,
          obscureText: true,
          decoration: InputDecoration(
            labelText: 'کلید اتصال؛ خالی یعنی بدون تغییر'.tr,
          ),
        ),
        FilledButton(
          onPressed: () async {
            try {
              await context.read<Api>().tool('semantic_settings', {
                'url': url.text,
                'model': model.text,
                if (keyText.text.isNotEmpty) 'api_key': keyText.text,
              });
              if (context.mounted) toast(context, 'تنظیمات ذخیره شد'.tr);
            } catch (e) {
              if (context.mounted) toast(context, '$e');
            }
          },
          child: Text('ذخیره تنظیمات جستجوی معنایی'.tr),
        ),
        const Divider(),
        Text(
          'بودجه‌ها بر اساس مصرف ثبت‌شده یا تخمینی هستند؛ این اعداد صورت‌حساب تأییدشده ارائه‌دهنده نیستند.'.tr,
        ),
        for (final agent in agents)
          ListTile(
            title: Text(agent['name']),
            subtitle: Text('${agent['model'] ?? agent['kind']}'),
            trailing: const Icon(Icons.tune),
            onTap: () => _edit(agent),
          ),
      ],
    ),
  );
  Future<void> _edit(dynamic agent) async {
    final limits = (agent['limits'] as Map?) ?? {};
    final tokens = TextEditingController(
      text: '${limits['daily_tokens'] ?? 0}',
    );
    final parallel = TextEditingController(
      text: '${limits['max_parallel'] ?? 0}',
    );
    var paused = limits['paused'] == true;
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text(agent['name']),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              SwitchListTile(
                title: Text('توقف اجرای اتصال'.tr),
                value: paused,
                onChanged: (v) => set(() => paused = v),
              ),
              TextField(
                controller: tokens,
                keyboardType: TextInputType.number,
                decoration: InputDecoration(
                  labelText: 'توکن در ۲۴ ساعت؛ صفر یعنی نامحدود'.tr,
                ),
              ),
              TextField(
                controller: parallel,
                keyboardType: TextInputType.number,
                decoration: InputDecoration(
                  labelText: 'حداکثر اجرای هم‌زمان؛ صفر یعنی نامحدود'.tr,
                ),
              ),
            ],
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(ctx),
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
    if (ok == true && mounted) {
      try {
        await context.read<Api>().tool('set_connection_limits', {
          'agent_id': agent['id'],
          'daily_tokens': int.tryParse(tokens.text) ?? 0,
          'max_parallel': int.tryParse(parallel.text) ?? 0,
          'paused': paused,
        });
        await _load();
      } catch (e) {
        if (mounted) toast(context, '$e');
      }
    }
    tokens.dispose();
    parallel.dispose();
  }
}
