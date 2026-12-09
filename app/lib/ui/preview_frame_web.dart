import 'dart:ui_web' as ui;

import 'package:flutter/material.dart';
import 'package:web/web.dart' as web;
import '../l10n.dart';

class PreviewFrame extends StatefulWidget {
  const PreviewFrame(this.url, {super.key});
  final String url;
  @override
  State<PreviewFrame> createState() => _PreviewFrameState();
}

class _PreviewFrameState extends State<PreviewFrame> {
  static int serial = 0;
  late final String view;
  @override
  void initState() {
    super.initState();
    view = 'taskman-preview-${serial++}';
    ui.platformViewRegistry.registerViewFactory(
      view,
      (_) => web.HTMLIFrameElement()
        ..src = widget.url
        ..title = 'پیش‌نمایش سند'.tr
        ..style.border = '0'
        ..style.width = '100%'
        ..style.height = '100%',
    );
  }

  @override
  Widget build(BuildContext context) => HtmlElementView(viewType: view);
}
