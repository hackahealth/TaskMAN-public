import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../settings.dart';
import '../sync.dart';
import '../l10n.dart';

/// Nothing is shown before login.
class LoginPage extends StatefulWidget {
  const LoginPage({super.key});
  @override
  State<LoginPage> createState() => _LoginPageState();
}

class _LoginPageState extends State<LoginPage> {
  late final TextEditingController url;
  final user = TextEditingController();
  final pass = TextEditingController();
  bool busy = false;
  bool showServer = !kIsWeb;
  String? error;

  @override
  void initState() {
    super.initState();
    final s = context.read<Settings>();
    url = TextEditingController(text: s.serverUrl);
    user.text = s.username ?? '';
  }

  Future<void> _login() async {
    if (user.text.trim().isEmpty || pass.text.isEmpty) return;
    if (!RegExp(r'^https?://', caseSensitive: false).hasMatch(url.text.trim())) {
      setState(() {
        showServer = true;
        error = 'آدرس سرور TaskMAN خود را وارد کنید (مثلاً https://task.example.com)'.tr;
      });
      return;
    }
    setState(() {
      busy = true;
      error = null;
    });
    try {
      await context.read<SyncService>().signIn(url.text.trim(), user.text.trim(), pass.text);
    } on ApiException catch (e) {
      setState(() => error = e.status == 401
          ? 'نام کاربری یا رمز عبور اشتباه است'.tr
          : e.status == 429
              ? 'تعداد تلاش‌های ناموفق زیاد بود؛ ۱۵ دقیقهٔ دیگر دوباره امتحان کنید'.tr
              : e.message);
    } catch (_) {
      setState(() => error = 'اتصال به سرور ممکن نشد'.tr);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: Center(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(24),
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 380),
            child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              Icon(Icons.task_alt, size: 56, color: Theme.of(context).colorScheme.primary),
              const SizedBox(height: 8),
              Text('TaskMAN', textAlign: TextAlign.center, style: Theme.of(context).textTheme.headlineSmall),
              const SizedBox(height: 24),
              if (showServer)
                TextField(
                  controller: url,
                  textDirection: TextDirection.ltr,
                  keyboardType: TextInputType.url,
                  decoration: InputDecoration(labelText: 'آدرس سرور'.tr, hintText: 'https://task.example.com'),
                ),
              TextField(
                controller: user,
                textDirection: TextDirection.ltr,
                autofocus: true,
                decoration: InputDecoration(labelText: 'نام کاربری'.tr),
              ),
              TextField(
                controller: pass,
                obscureText: true,
                textDirection: TextDirection.ltr,
                decoration: InputDecoration(labelText: 'رمز عبور'.tr),
                onSubmitted: (_) => _login(),
              ),
              if (error != null)
                Padding(
                  padding: const EdgeInsets.only(top: 12),
                  child: Text(error!, style: TextStyle(color: Theme.of(context).colorScheme.error)),
                ),
              const SizedBox(height: 20),
              FilledButton(onPressed: busy ? null : _login, child: Text(busy ? 'در حال ورود…'.tr : 'ورود'.tr)),
              if (!showServer)
                TextButton(onPressed: () => setState(() => showServer = true), child: Text('تغییر آدرس سرور'.tr)),
            ]),
          ),
        ),
      ),
    );
  }
}
