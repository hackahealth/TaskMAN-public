import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../store.dart';
import '../store17.dart';
import '../l10n.dart';
import 'common.dart';
import 'task_meta.dart';

/// Ticks once a second while [running] so elapsed time stays live.
class _Ticker extends StatefulWidget {
  const _Ticker({required this.builder});
  final WidgetBuilder builder;
  @override
  State<_Ticker> createState() => _TickerState();
}

class _TickerState extends State<_Ticker> {
  Timer? _t;
  @override
  void initState() {
    super.initState();
    _t = Timer.periodic(const Duration(seconds: 1), (_) {
      if (mounted) setState(() {});
    });
  }

  @override
  void dispose() {
    _t?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => widget.builder(context);
}

int elapsedSec(TimeEntry e) => ((DateTime.now().millisecondsSinceEpoch - e.startedAt) / 1000).floor();

/// Strip shown across the app while a timer runs: task title, elapsed time, open and stop.
class RunningTimerBar extends StatelessWidget {
  const RunningTimerBar({super.key});

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final e = state.runningTimer();
    if (e == null) return const SizedBox.shrink();
    final t = state.task(e.taskId);
    final scheme = Theme.of(context).colorScheme;
    return Material(
      color: scheme.tertiaryContainer,
      child: InkWell(
        onTap: () => openTask(context, e.taskId),
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
          child: Row(children: [
            Icon(Icons.timer_outlined, size: 18, color: scheme.onTertiaryContainer),
            const SizedBox(width: 8),
            Expanded(
              child: Text(
                t?.title ?? 'تسک'.tr,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: TextStyle(color: scheme.onTertiaryContainer),
              ),
            ),
            _Ticker(
              builder: (_) => Text(
                clockLabel(elapsedSec(e)),
                style: TextStyle(color: scheme.onTertiaryContainer, fontFeatures: const [FontFeature.tabularFigures()]),
              ),
            ),
            IconButton(
              visualDensity: VisualDensity.compact,
              tooltip: 'توقف زمان‌سنج'.tr,
              icon: const Icon(Icons.stop_circle_outlined),
              onPressed: () => stopTimerFlow(context, state),
            ),
          ]),
        ),
      ),
    );
  }
}

/// Small running-timer indicator for app bars (shows only while a timer runs).
class TimerAction extends StatelessWidget {
  const TimerAction({super.key});
  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final e = state.runningTimer();
    if (e == null) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 4),
      child: ActionChip(
        avatar: const Icon(Icons.timer, size: 16, color: Colors.red),
        label: _Ticker(builder: (_) => Text(clockLabel(elapsedSec(e)))),
        tooltip: state.task(e.taskId)?.title,
        onPressed: () => openTask(context, e.taskId),
      ),
    );
  }
}

Future<void> stopTimerFlow(BuildContext context, AppState state) async {
  final note = await promptText(context, 'توقف زمان‌سنج'.tr, hint: 'یادداشت (اختیاری)'.tr, ok: 'توقف'.tr);
  if (note == null) return;
  await state.stopTimer(note: note.trim().isEmpty ? null : note.trim());
  if (context.mounted) toast(context, 'زمان ثبت شد'.tr);
}
