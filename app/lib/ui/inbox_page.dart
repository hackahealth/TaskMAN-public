import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../store.dart';
import '../voice.dart';
import 'ai_page.dart';
import 'common.dart';
import 'task_tree.dart';
import '../l10n.dart';

class InboxPage extends StatelessWidget {
  const InboxPage({super.key});

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final items = state.inbox();
    return Scaffold(
      appBar: AppBar(title: Text('صندوق ورودی'.tr)),
      floatingActionButton: Column(mainAxisSize: MainAxisSize.min, children: [
        FloatingActionButton.small(
          heroTag: 'voice-inbox',
          tooltip: 'ویس (به متن و تسک تبدیل می‌شود)'.tr,
          onPressed: () => addVoiceNote(context, state),
          child: const Icon(Icons.mic),
        ),
        const SizedBox(height: 10),
        FloatingActionButton(
          heroTag: 'note-inbox',
          tooltip: 'یادداشت سریع'.tr,
          onPressed: () async {
            final s = await promptText(context, 'تسک سریع (بدون پروژه)'.tr);
            if (s != null && s.trim().isNotEmpty) await state.addTask(title: s.trim());
          },
          child: const Icon(Icons.add),
        ),
      ]),
      body: Column(children: [
        FutureBuilder(
          future: state.pendingCounts(),
          builder: (_, s) {
            final c = s.data;
            if (c == null || c.inbox + c.notes + c.briefs == 0) return const SizedBox.shrink();
            return Card(
              margin: const EdgeInsets.all(12),
              child: ListTile(
                leading: const Icon(Icons.auto_awesome),
                title: Text('کارهای معوق هوش مصنوعی'.tr),
                subtitle: Text(('بدون پروژه: {0} · توضیحات پردازش‌نشده: {1} · ' 'خلاصهٔ قدیمی: {2}\n' 'از هر مدل متصل بخواهید: «کارهای معوق TaskMAN رو انجام بده»').trArgs([faDigits(c.inbox), faDigits(c.notes), faDigits(c.briefs)])),
                isThreeLine: true,
                trailing: const Icon(Icons.chevron_left),
                onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const AiPage())),
              ),
            );
          },
        ),
        Expanded(
          child: items.isEmpty
              ? EmptyHint('صندوق ورودی خالی است.\nتماس‌ها، پیامک‌ها و پیام‌های فورواردشده‌ای که پروژه ندارند اینجا می‌آیند.'.tr)
              : ListView.separated(
                  itemCount: items.length,
                  separatorBuilder: (_, _) => const Divider(height: 1),
                  itemBuilder: (_, i) {
                    final t = items[i];
                    return Column(children: [
                      SizedBox(height: 64, child: TaskTree(roots: [t], showDone: true)),
                      Align(
                        alignment: AlignmentDirectional.centerEnd,
                        child: TextButton.icon(
                          icon: const Icon(Icons.drive_file_move_outline, size: 18),
                          label: Text('انتقال به پروژه'.tr),
                          onPressed: () async {
                            final pid = await pickProject(context, state);
                            if (pid != null) await state.moveTask(t, projectId: pid);
                          },
                        ),
                      ),
                    ]);
                  },
                ),
        ),
      ]),
    );
  }
}
