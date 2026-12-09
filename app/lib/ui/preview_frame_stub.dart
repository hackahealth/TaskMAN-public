import 'package:flutter/material.dart';
import 'package:url_launcher/url_launcher.dart';
import '../l10n.dart';

class PreviewFrame extends StatelessWidget {
  const PreviewFrame(this.url, {super.key});
  final String url;
  @override
  Widget build(BuildContext context) => Center(
    child: FilledButton.icon(
      icon: const Icon(Icons.open_in_browser),
      label: Text('نمایش آنلاین سند'.tr),
      onPressed: () =>
          launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication),
    ),
  );
}
