import 'dart:async';
import 'dart:typed_data';

import 'package:audioplayers/audioplayers.dart';
import 'package:flutter/material.dart';
import 'package:record/record.dart';

import 'api.dart';
import 'models.dart';
import 'store.dart';
import 'ui/common.dart';
import 'upload_queue.dart';
import 'voice_file.dart';
import 'l10n.dart';

export 'upload_queue.dart' show QueuedUpload, UploadQueue;

/// Bottom sheet that records a voice note (tap to start, tap to send) — like a messenger.
/// Returns the saved recording, or null when cancelled.
Future<({String path, Uint8List? data, int ms, String name})?> recordVoice(BuildContext context) =>
    showModalBottomSheet(context: context, isDismissible: false, enableDrag: false, builder: (_) => const _RecorderSheet());

class _RecorderSheet extends StatefulWidget {
  const _RecorderSheet();
  @override
  State<_RecorderSheet> createState() => _RecorderSheetState();
}

class _RecorderSheetState extends State<_RecorderSheet> {
  final rec = AudioRecorder();
  final id = newId();
  Timer? timer;
  int ms = 0;
  bool recording = false;
  String? error;
  double level = 0;
  StreamSubscription<Amplitude>? amp;

  String get ext => voiceOnWeb ? 'webm' : 'm4a';

  @override
  void initState() {
    super.initState();
    _start();
  }

  Future<void> _start() async {
    try {
      if (!await rec.hasPermission()) {
        setState(() => error = 'اجازهٔ میکروفون داده نشد'.tr);
        return;
      }
      final path = await voicePath(id, ext);
      await rec.start(
          RecordConfig(encoder: voiceOnWeb ? AudioEncoder.opus : AudioEncoder.aacLc, bitRate: 64000, sampleRate: 44100, numChannels: 1),
          path: path);
      amp = rec.onAmplitudeChanged(const Duration(milliseconds: 120)).listen((a) {
        if (mounted) setState(() => level = ((a.current + 50) / 50).clamp(0, 1).toDouble());
      });
      timer = Timer.periodic(const Duration(milliseconds: 200), (_) => setState(() => ms += 200));
      setState(() => recording = true);
    } catch (e) {
      setState(() => error = 'ضبط ممکن نشد: {0}'.trArgs([e]));
    }
  }

  Future<void> _stop({required bool send}) async {
    timer?.cancel();
    await amp?.cancel();
    String? path;
    try {
      path = await rec.stop();
    } catch (_) {}
    await rec.dispose();
    if (!mounted) return;
    if (!send || path == null || ms < 700) {
      if (!voiceOnWeb) await deleteVoice(path);
      if (mounted) Navigator.pop(context);
      return;
    }
    // In the browser the file only lives in memory (blob:), so keep the bytes in the queue.
    final data = voiceOnWeb ? await readVoice(path) : null;
    final name = 'voice-${DateTime.now().toIso8601String().substring(0, 19).replaceAll(':', '-')}.$ext';
    if (mounted) Navigator.pop(context, (path: voiceOnWeb ? '' : path, data: data, ms: ms, name: name));
  }

  @override
  void dispose() {
    timer?.cancel();
    amp?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final sec = ms ~/ 1000;
    final cs = Theme.of(context).colorScheme;
    return SafeArea(
      child: Padding(
        padding: const EdgeInsets.fromLTRB(24, 20, 24, 24),
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          if (error != null) ...[
            Text(error!, style: TextStyle(color: cs.error)),
            const SizedBox(height: 12),
            TextButton(onPressed: () => Navigator.pop(context), child: Text('بستن'.tr)),
          ] else ...[
            Row(children: [
              Icon(Icons.fiber_manual_record, color: recording ? Colors.red : Colors.grey, size: 14),
              const SizedBox(width: 8),
              Text(faDigits('${sec ~/ 60}:${(sec % 60).toString().padLeft(2, '0')}'), style: Theme.of(context).textTheme.headlineSmall),
              const SizedBox(width: 16),
              Expanded(child: LinearProgressIndicator(value: recording ? level : 0, minHeight: 6)),
            ]),
            const SizedBox(height: 8),
            Text('در حال ضبط… اگر اینترنت نباشد، ویس روی گوشی می‌ماند و در اولین اتصال ارسال می‌شود.'.tr,
                style: TextStyle(fontSize: 12)),
            const SizedBox(height: 16),
            Row(mainAxisAlignment: MainAxisAlignment.spaceEvenly, children: [
              IconButton.outlined(
                  iconSize: 28, tooltip: 'لغو'.tr, icon: const Icon(Icons.delete_outline), onPressed: () => _stop(send: false)),
              IconButton.filled(
                  iconSize: 40, tooltip: 'ارسال'.tr, icon: const Icon(Icons.send), onPressed: recording ? () => _stop(send: true) : null),
            ]),
          ],
        ]),
      ),
    );
  }
}

/// Plays a voice note: from the device (not yet uploaded) or downloaded from the server.
class VoicePlayer extends StatefulWidget {
  const VoicePlayer({super.key, this.attachment, this.queued, this.api, this.label});
  final Attachment? attachment;
  final QueuedUpload? queued;
  final Api? api;
  final String? label;
  @override
  State<VoicePlayer> createState() => _VoicePlayerState();
}

class _VoicePlayerState extends State<VoicePlayer> {
  final player = AudioPlayer();
  Duration pos = Duration.zero;
  Duration? dur;
  bool playing = false;
  bool loading = false;
  Source? source;
  final subs = <StreamSubscription>[];

  @override
  void initState() {
    super.initState();
    if (widget.queued?.durationMs != null) dur = Duration(milliseconds: widget.queued!.durationMs!);
    subs
      ..add(player.onPositionChanged.listen((p) => setState(() => pos = p)))
      ..add(player.onDurationChanged.listen((d) => setState(() => dur = d)))
      ..add(player.onPlayerStateChanged.listen((s) => setState(() => playing = s == PlayerState.playing)))
      ..add(player.onPlayerComplete.listen((_) => setState(() => pos = Duration.zero)));
  }

  @override
  void dispose() {
    for (final s in subs) {
      s.cancel();
    }
    player.dispose();
    super.dispose();
  }

  Future<Source> _source() async {
    if (source != null) return source!;
    final q = widget.queued;
    if (q != null) {
      if (q.data != null) return source = BytesSource(q.data!, mimeType: 'audio/webm');
      return source = DeviceFileSource(q.localPath!);
    }
    final a = widget.attachment!;
    final bytes = await widget.api!.download('/api/attachments/${a.id}');
    if (voiceOnWeb) return source = BytesSource(bytes, mimeType: a.mime);
    return source = DeviceFileSource(await tempVoice(bytes, '${a.id}-${a.fileName ?? 'voice'}'));
  }

  Future<void> _toggle() async {
    if (playing) {
      await player.pause();
      return;
    }
    setState(() => loading = true);
    try {
      if (pos > Duration.zero) {
        await player.resume();
      } else {
        await player.play(await _source());
      }
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    } catch (e) {
      if (mounted) toast(context, 'پخش ممکن نشد: {0}'.trArgs([e]));
    } finally {
      if (mounted) setState(() => loading = false);
    }
  }

  String _t(Duration d) => faDigits('${d.inMinutes}:${(d.inSeconds % 60).toString().padLeft(2, '0')}');

  @override
  Widget build(BuildContext context) {
    final total = dur ?? Duration.zero;
    final q = widget.queued;
    return Card(
      margin: const EdgeInsets.symmetric(vertical: 3),
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
        child: Row(children: [
          loading
              ? const Padding(padding: EdgeInsets.all(12), child: SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2)))
              : IconButton(icon: Icon(playing ? Icons.pause_circle : Icons.play_circle, size: 32), onPressed: _toggle),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
              Slider(
                value: total.inMilliseconds == 0 ? 0 : pos.inMilliseconds.clamp(0, total.inMilliseconds).toDouble(),
                max: total.inMilliseconds == 0 ? 1 : total.inMilliseconds.toDouble(),
                onChanged: total.inMilliseconds == 0 ? null : (v) => player.seek(Duration(milliseconds: v.toInt())),
              ),
              Padding(
                padding: const EdgeInsetsDirectional.only(start: 16, bottom: 4),
                child: Text(
                  [
                    if (total > Duration.zero) '${_t(pos)} / ${_t(total)}',
                    if (widget.label != null) widget.label!,
                    if (q != null) q.lastError == null ? '⏳ منتظر اینترنت برای ارسال'.tr : '⚠️ ${q.lastError}',
                  ].join(' · '),
                  style: Theme.of(context).textTheme.bodySmall,
                ),
              ),
            ]),
          ),
        ]),
      ),
    );
  }
}

/// Record a voice note and attach it to [task]; without a task a new Inbox (or [projectId]) task is made for it,
/// which an AI turns into text and sub-tasks. Works offline: everything is saved locally and synced later.
Future<void> addVoiceNote(BuildContext context, AppState state, {Task? task, String? projectId}) async {
  final r = await recordVoice(context);
  if (r == null) return;
  final secs = (r.ms / 1000).round();
  final t = task ??
      await state.addTask(
        title: 'ویس {0} ({1} ثانیه)'.trArgs([jDate(nowMs(), time: true), faDigits(secs)]),
        projectId: projectId,
        source: 'audio',
      );
  await UploadQueue.add(state.db,
      taskId: t.id, fileName: r.name, localPath: r.path, data: r.data, size: r.data?.length ?? 0, durationMs: r.ms);
  await state.log(t.projectId, t.id, 'task_updated', 'ویس ضبط شد ({0} ثانیه)'.trArgs([faDigits(secs)]));
  state.onLocalChange?.call();
  if (context.mounted) toast(context, task == null ? 'ویس ثبت شد؛ هوش مصنوعی آن را به متن و تسک تبدیل می‌کند'.tr : 'ویس اضافه شد'.tr);
}
