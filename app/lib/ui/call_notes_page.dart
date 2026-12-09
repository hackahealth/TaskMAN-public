import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../capture.dart';
import '../store.dart';
import 'common.dart';
import '../l10n.dart';

/// Calls: those still waiting for notes, and the full call history (any call can get notes).
/// Each note goes into the call's task (and is later turned into sub-tasks by an AI).
class CallNotesPage extends StatefulWidget {
  const CallNotesPage({super.key, this.openLatest = false});

  /// Opened from the "after call" notification: show the note box for the latest call right away.
  final bool openLatest;
  @override
  State<CallNotesPage> createState() => _CallNotesPageState();
}

class _CallNotesPageState extends State<CallNotesPage> {
  Future<List<Map<String, Object?>>>? _pending;
  Future<List<Map<String, Object?>>>? _history;

  @override
  void initState() {
    super.initState();
    _reload(scan: true);
    if (widget.openLatest) WidgetsBinding.instance.addPostFrameCallback((_) => _openLatest());
  }

  void _reload({bool scan = false}) {
    final cap = Capture.instance;
    if (cap == null) return;
    // Scan first so a call that just ended is already in the list.
    final ready = scan ? cap.scan() : Future.value(0);
    setState(() {
      _pending = ready.then((_) => cap.pendingCalls());
      _history = ready.then((_) => cap.callHistory());
    });
  }

  Future<void> _openLatest() async {
    final cap = Capture.instance;
    if (cap == null) return;
    await cap.scan();
    final call = await cap.latestCall();
    if (!mounted) return;
    if (call == null) {
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('تماسی در گزارش تماس‌های گوشی پیدا نشد'.tr)));
      return;
    }
    await _note(call);
  }

  Future<void> _note(Map<String, Object?> call) async {
    final cap = Capture.instance!;
    final state = context.read<AppState>();
    await callNoteDialog(context, state, cap, call);
    if (mounted) _reload();
  }

  @override
  Widget build(BuildContext context) {
    final cap = Capture.instance;
    return DefaultTabController(
      length: 2,
      child: Scaffold(
        appBar: AppBar(
          title: Text('تماس‌ها'.tr),
          actions: [IconButton(tooltip: 'به‌روزرسانی'.tr, icon: const Icon(Icons.refresh), onPressed: () => _reload(scan: true))],
          bottom: TabBar(tabs: [Tab(text: 'بدون توضیح'.tr), Tab(text: 'تاریخچه تماس‌ها'.tr)]),
        ),
        body: cap == null
            ? EmptyHint('فقط در اندروید'.tr)
            : TabBarView(children: [
                _list(_pending, empty: 'همهٔ تماس‌ها توضیح دارند 👌'.tr, canSkip: true),
                _list(_history, empty: 'تماسی در ۳۰ روز گذشته نیست (یا اجازهٔ دسترسی به تماس‌ها داده نشده)'.tr),
              ]),
      ),
    );
  }

  Widget _list(Future<List<Map<String, Object?>>>? future, {required String empty, bool canSkip = false}) {
    final state = context.watch<AppState>();
    return FutureBuilder<List<Map<String, Object?>>>(
      future: future,
      builder: (_, s) {
        if (s.connectionState != ConnectionState.done) return const Center(child: CircularProgressIndicator());
        final calls = s.data ?? [];
        if (calls.isEmpty) return EmptyHint(empty, icon: Icons.call_end);
        return RefreshIndicator(
          onRefresh: () async => _reload(scan: true),
          child: ListView.separated(
            itemCount: calls.length,
            separatorBuilder: (_, _) => const Divider(height: 1),
            itemBuilder: (_, i) {
              final c = calls[i];
              final task = state.task(c['task_id'] as String?);
              final project = state.project(task?.projectId);
              final hasNote = (task?.description ?? '').trim().isNotEmpty;
              final dur = c['duration'] as int? ?? 0;
              return ListTile(
                leading: Icon(_icon(c['direction'] as String?), color: _missed(c['direction'] as String?) ? Colors.red : null),
                title: Text('${c['name']}'),
                subtitle: Text([
                  jDate(c['started_at'] as int, time: true),
                  if (dur > 0) '${faDigits(dur ~/ 60)}:${faDigits((dur % 60).toString().padLeft(2, '0'))}',
                  project?.name ?? (task == null ? 'ثبت‌نشده'.tr : 'بدون پروژه'.tr),
                  if (hasNote) task!.description!.trim().split('\n').last,
                ].join(' · '), maxLines: 2, overflow: TextOverflow.ellipsis),
                trailing: canSkip
                    ? IconButton(
                        tooltip: 'توضیح لازم نیست'.tr,
                        icon: const Icon(Icons.close),
                        onPressed: () async {
                          await Capture.instance!.skipCall(c['call_id'] as String);
                          _reload();
                        },
                      )
                    : Icon(hasNote ? Icons.sticky_note_2 : Icons.edit_note, color: hasNote ? Colors.green : null),
                onTap: () => _note(c),
              );
            },
          ),
        );
      },
    );
  }

  static bool _missed(String? d) => d == 'missed' || d == 'rejected';
  static IconData _icon(String? d) => switch (d) {
        'outgoing' => Icons.call_made,
        'missed' || 'rejected' => Icons.call_missed,
        _ => Icons.call_received,
      };
}

Future<void> callNoteDialog(BuildContext context, AppState state, Capture cap, Map<String, Object?> call) async {
  final task = state.task(call['task_id'] as String?);
  final previous = (task?.description ?? '').trim();
  final note = TextEditingController();
  String? projectId = task?.projectId ?? state.contactForPhone(call['phone'] as String?)?.projectId;
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, set) => AlertDialog(
        title: Text('توضیحات تماس با {0}'.trArgs([call['name']])),
        content: SizedBox(
          width: 480,
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            Text(jDate(call['started_at'] as int, time: true), style: Theme.of(ctx).textTheme.bodySmall),
            if (previous.isNotEmpty)
              Container(
                width: double.infinity,
                margin: const EdgeInsets.symmetric(vertical: 8),
                padding: const EdgeInsets.all(8),
                constraints: const BoxConstraints(maxHeight: 140),
                decoration: BoxDecoration(
                  color: Theme.of(ctx).colorScheme.surfaceContainerHighest,
                  borderRadius: BorderRadius.circular(8),
                ),
                child: SingleChildScrollView(child: Text(previous)),
              ),
            TextField(
              controller: note,
              autofocus: true,
              maxLines: 8,
              minLines: 3,
              decoration: InputDecoration(hintText: 'چه گفته شد؟ چه کاری باید انجام شود؟'.tr),
            ),
            const SizedBox(height: 8),
            ListTile(
              contentPadding: EdgeInsets.zero,
              leading: const Icon(Icons.folder_outlined),
              title: Text(state.project(projectId)?.name ?? 'بدون پروژه (صندوق ورودی)'.tr),
              subtitle: Text('تغییر پروژه'.tr),
              onTap: () async {
                final pid = await pickProject(ctx, state, allowInbox: true);
                if (pid != null) set(() => projectId = pid.isEmpty ? null : pid);
              },
            ),
          ]),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('بعداً'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('ثبت'.tr)),
        ],
      ),
    ),
  );
  if (ok != true) return;
  final recorded = await cap.ensureCallRecorded(call);
  await cap.saveCallNote(recorded['call_id'] as String, note.text, projectId: projectId, setProject: true);
  // Offer to remember the number for this project.
  if (projectId != null && state.contactForPhone(call['phone'] as String?) == null && context.mounted) {
    if (await confirm(context, ('شمارهٔ {0} به مخاطبین «{1}» اضافه شود؟\n' 'از این به بعد تماس‌هایش خودکار در این پروژه ثبت می‌شود.').trArgs([call['phone'], state.project(projectId)?.name]))) {
      await state.addContact(projectId!, call['name'] as String? ?? call['phone'] as String, call['phone'] as String);
    }
  }
}
