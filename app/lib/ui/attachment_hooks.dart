import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';
import 'package:provider/provider.dart';

import '../l10n.dart';
import '../models.dart';
import '../store.dart';
import '../upload_queue.dart';
import '../voice.dart' show recordVoice;
import '../voice_file.dart';
import 'common.dart';

/// Hook the task/comment screens call to add a file. [kind] is `voice` or `photo`.
/// Returns the attachment id (usable as a comment's attachment_id at once, also offline), or null when cancelled.
typedef AttachmentPicker = Future<String?> Function(
  BuildContext context,
  String taskId,
  String kind,
);

/// Where the UI gets its picker from; set at app startup (main.dart) and replaceable in tests.
class AttachmentHooks {
  static AttachmentPicker? picker = pickAttachment;
}

/// Default [AttachmentPicker]: records a voice note or takes/chooses a photo, keeps it on the device and queues it
/// for upload (resumable, sent when online). The returned id is the queue id, which the server keeps as the
/// attachment id.
Future<String?> pickAttachment(
  BuildContext context,
  String taskId,
  String kind,
) async {
  final state = context.read<AppState>();
  if (kind == 'voice') {
    final r = await recordVoice(context);
    if (r == null) return null;
    final id = await queueVoice(state, taskId, r);
    return id;
  }
  if (kind == 'photo') {
    final photo = await pickPhoto(context);
    if (photo == null) return null;
    return queuePhoto(state, taskId, photo);
  }
  throw ArgumentError('unknown attachment kind: $kind');
}

/// Queues a recorded voice note for [taskId]; returns the attachment id.
Future<String> queueVoice(
  AppState state,
  String taskId,
  ({String path, Uint8List? data, int ms, String name}) r,
) async {
  final id = await UploadQueue.add(
    state.db,
    taskId: taskId,
    fileName: r.name,
    localPath: r.path,
    data: r.data,
    size: r.data?.length ?? 0,
    durationMs: r.ms,
    kind: 'voice',
  );
  final t = state.task(taskId);
  await state.log(
    t?.projectId,
    taskId,
    'task_updated',
    'ویس ضبط شد ({0} ثانیه)'.trArgs([faDigits((r.ms / 1000).round())]),
  );
  state.onLocalChange?.call();
  return id;
}

/// A photo picked from the camera or the gallery.
typedef PickedPhoto = ({Uint8List bytes, String name, String mime});

/// Asks camera or gallery, then returns the (resized) photo. Null when cancelled.
Future<PickedPhoto?> pickPhoto(
  BuildContext context, {
  ImageSource? source,
}) async {
  final src =
      source ??
      await showModalBottomSheet<ImageSource>(
        context: context,
        builder: (ctx) => SafeArea(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              ListTile(
                leading: const Icon(Icons.photo_camera_outlined),
                title: Text('گرفتن عکس'.tr),
                onTap: () => Navigator.pop(ctx, ImageSource.camera),
              ),
              ListTile(
                leading: const Icon(Icons.photo_library_outlined),
                title: Text('انتخاب از گالری'.tr),
                onTap: () => Navigator.pop(ctx, ImageSource.gallery),
              ),
            ],
          ),
        ),
      );
  if (src == null) return null;
  try {
    final x = await ImagePicker().pickImage(
      source: src,
      maxWidth: 2400,
      maxHeight: 2400,
      imageQuality: 82,
    );
    if (x == null) return null;
    final bytes = await x.readAsBytes();
    final lower = x.name.toLowerCase();
    final ext = lower.endsWith('.png')
        ? 'png'
        : lower.endsWith('.webp')
        ? 'webp'
        : lower.endsWith('.heic')
        ? 'heic'
        : 'jpg';
    final stamp = DateTime.now()
        .toIso8601String()
        .substring(0, 19)
        .replaceAll(':', '-');
    return (
      bytes: bytes,
      name: 'photo-$stamp.$ext',
      mime: ext == 'jpg' ? 'image/jpeg' : 'image/$ext',
    );
  } catch (e) {
    if (context.mounted) toast(context, 'عکس گرفته نشد: {0}'.trArgs([e]));
    return null;
  }
}

/// Keeps the photo on the device and queues it for [taskId]; returns the attachment id.
Future<String> queuePhoto(
  AppState state,
  String taskId,
  PickedPhoto photo,
) async {
  final id = newId();
  final ext = photo.name.split('.').last;
  final path = await keepFile(photo.bytes, id, ext);
  await UploadQueue.add(
    state.db,
    id: id,
    taskId: taskId,
    fileName: photo.name,
    localPath: path,
    // In the browser (no file system) the bytes stay in the queue.
    data: path.isEmpty ? photo.bytes : null,
    size: photo.bytes.length,
    kind: 'photo',
    mime: photo.mime,
  );
  final t = state.task(taskId);
  await state.log(t?.projectId, taskId, 'task_updated', 'عکس پیوست شد'.tr);
  state.onLocalChange?.call();
  return id;
}

/// Shown while a queued file has no server copy yet.
String queuedLabel(QueuedUpload q) =>
    q.lastError == null ? '⏳ منتظر اینترنت برای ارسال'.tr : '⚠️ ${q.lastError}';

/// Convenience for the inbox: a voice/photo/text capture saved as a new inbox item (kind inbox).
Future<Task?> captureToInbox(
  BuildContext context,
  String mode, {
  String source = 'widget',
  String? text,
}) async {
  final state = context.read<AppState>();
  final stamp = jDate(nowMs(), time: true);
  if (mode == 'voice') {
    final r = await recordVoice(context);
    if (r == null) return null;
    final t = await state.captureInbox(
      source: source,
      title: 'ویس {0} ({1} ثانیه)'.trArgs([
        stamp,
        faDigits((r.ms / 1000).round()),
      ]),
    );
    await queueVoice(state, t.id, r);
    return t;
  }
  if (mode == 'photo') {
    if (!context.mounted) return null;
    final photo = await pickPhoto(context, source: ImageSource.camera);
    if (photo == null) return null;
    final t = await state.captureInbox(
      source: source,
      title: 'عکس {0}'.trArgs([stamp]),
    );
    await queuePhoto(state, t.id, photo);
    return t;
  }
  final body = (text ?? '').trim();
  if (body.isEmpty) return null;
  return state.captureInbox(text: body, source: source);
}
