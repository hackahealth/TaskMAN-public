import 'package:flutter/material.dart';

import 'l10n.dart';
import 'ui/attachment_hooks.dart';
import 'ui/common.dart';

/// Route name used by the quick-add home-screen widget: `/quick-capture?mode=text|voice|photo`.
const quickCaptureRoute = '/quick-capture';

/// Builds the page for a `/quick-capture?mode=…` route name, or null for other routes.
Route<void>? quickCaptureRouteFor(RouteSettings s) {
  final uri = Uri.tryParse(s.name ?? '');
  if (uri == null || uri.path != quickCaptureRoute) return null;
  return MaterialPageRoute(
    settings: s,
    builder: (_) =>
        QuickCapturePage(mode: uri.queryParameters['mode'] ?? 'text'),
  );
}

/// Small capture screen opened from the quick-add widget (or anywhere): saves straight into the inbox
/// (kind inbox, source widget), offline-first. Voice notes then go through the server's voice → AI flow,
/// which turns them into text and later assigns a project/task.
class QuickCapturePage extends StatefulWidget {
  const QuickCapturePage({
    super.key,
    required this.mode,
    this.source = 'widget',
  });
  final String mode;
  final String source;

  @override
  State<QuickCapturePage> createState() => _QuickCapturePageState();
}

class _QuickCapturePageState extends State<QuickCapturePage> {
  final text = TextEditingController();
  bool busy = false;

  @override
  void initState() {
    super.initState();
    if (widget.mode == 'voice' || widget.mode == 'photo') {
      WidgetsBinding.instance.addPostFrameCallback(
        (_) => _capture(widget.mode),
      );
    }
  }

  @override
  void dispose() {
    text.dispose();
    super.dispose();
  }

  Future<void> _capture(String mode) async {
    if (busy) return;
    setState(() => busy = true);
    try {
      final t = await captureToInbox(
        context,
        mode,
        source: widget.source,
        text: text.text,
      );
      if (!mounted) return;
      if (t != null) {
        toast(
          context,
          mode == 'voice'
              ? 'ویس ثبت شد؛ هوش مصنوعی آن را به متن و تسک تبدیل می‌کند'.tr
              : 'در صندوق ورودی ثبت شد'.tr,
        );
        Navigator.of(context).maybePop();
      } else if (mode != 'text') {
        Navigator.of(context).maybePop();
      }
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final capturing = widget.mode != 'text';
    return Scaffold(
      appBar: AppBar(title: Text('ثبت سریع در صندوق ورودی'.tr)),
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: capturing
              ? Center(
                  child: busy
                      ? const CircularProgressIndicator()
                      : FilledButton.icon(
                          icon: Icon(
                            widget.mode == 'voice'
                                ? Icons.mic
                                : Icons.photo_camera,
                          ),
                          label: Text(
                            widget.mode == 'voice'
                                ? 'ضبط ویس'.tr
                                : 'گرفتن عکس'.tr,
                          ),
                          onPressed: () => _capture(widget.mode),
                        ),
                )
              : Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    TextField(
                      controller: text,
                      autofocus: true,
                      minLines: 3,
                      maxLines: 8,
                      textInputAction: TextInputAction.newline,
                      decoration: InputDecoration(
                        hintText: 'چه کاری باید انجام شود؟'.tr,
                        border: const OutlineInputBorder(),
                      ),
                    ),
                    const SizedBox(height: 12),
                    Row(
                      children: [
                        IconButton.outlined(
                          tooltip: 'ضبط ویس'.tr,
                          icon: const Icon(Icons.mic),
                          onPressed: busy ? null : () => _capture('voice'),
                        ),
                        const SizedBox(width: 8),
                        IconButton.outlined(
                          tooltip: 'گرفتن عکس'.tr,
                          icon: const Icon(Icons.photo_camera),
                          onPressed: busy ? null : () => _capture('photo'),
                        ),
                        const Spacer(),
                        FilledButton.icon(
                          icon: const Icon(Icons.inbox),
                          label: Text('ثبت'.tr),
                          onPressed: busy ? null : () => _capture('text'),
                        ),
                      ],
                    ),
                  ],
                ),
        ),
      ),
    );
  }
}
